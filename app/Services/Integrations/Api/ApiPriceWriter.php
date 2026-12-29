<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Exceptions\VariantException;
use App\Models\ApiToken;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Pricing\PriceTierService;
use App\Services\Variants\VariantService;
use App\Settings\IntegrationSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * API-08: prices, one transaction per row. Without a group the base price changes as an import row in «prices and stock
 * only» mode does (the model or VariantService, so the final price, history and card aggregates follow); with a group
 * the exact price or a tier goes through {@see PriceTierService}. Prices come as JSON strings only: no value ever passes
 * through a binary fraction (NF-180). Price lists are part 5a of the stage: `price_list` is always unknown for now.
 */
final class ApiPriceWriter
{
    private const MAX_QTY = 999999999;

    /** @var array<string, CustomerGroup|null> */
    private array $groups = [];

    public function __construct(
        private readonly ApiSkuIndex $index,
        private readonly PriceChangeContext $context,
        private readonly PriceTierService $tiers,
        private readonly VariantService $variants,
        private readonly ApiIndexNow $indexNow,
    ) {}

    /**
     * @param  list<mixed>  $rows
     */
    public function write(ApiToken $token, array $rows, ApiWriteBudget $budget): ApiWriteResult
    {
        $units = $this->index->find(array_values(array_filter(array_map(ApiSkuIndex::skuOf(...), $rows), fn (?string $sku): bool => $sku !== null)));
        $maxPercent = app(IntegrationSettings::class)->api_max_price_change_percent;

        return $this->context->run(PriceChangeSource::Api, null, function () use ($rows, $budget, $units, $maxPercent): ApiWriteResult {
            $items = [];
            $changed = [];
            $complete = true;

            foreach ($rows as $row) {
                if ($budget->spent()) {
                    $complete = false;

                    break;
                }

                $parsed = $this->parse($row);

                if (is_string($parsed)) {
                    $items[] = ['sku' => ApiSkuIndex::echoOf($row), 'result' => $parsed];

                    continue;
                }

                $ids = $units[mb_strtolower($parsed['sku'])] ?? null;
                $result = $ids === null ? 'not_found' : $this->transaction($ids, $parsed, $maxPercent);

                if ($result === 'ok' && $ids !== null) {
                    $changed[] = $ids['product'];
                }

                $items[] = ['sku' => $parsed['sku'], 'result' => $result];
            }

            $this->indexNow->queue($changed);

            return new ApiWriteResult($items, count($changed), $complete);
        }, apiTokenId: $token->id);
    }

    /**
     * The checked row, or the result that refuses it.
     *
     * @return array{sku: string, price: int, has_compare: bool, compare: int|null, group: CustomerGroup|null, min_qty: int}|string
     */
    private function parse(mixed $row): array|string
    {
        $sku = ApiSkuIndex::skuOf($row);

        if ($sku === null || ! is_object($row)) {
            return 'invalid';
        }

        $data = get_object_vars($row);
        $price = $this->kopecks($data['price'] ?? null);
        $hasCompare = array_key_exists('compare_at_price', $data);
        $compare = $hasCompare && $data['compare_at_price'] !== null ? $this->kopecks($data['compare_at_price']) : null;
        $groupCode = $data['group'] ?? null;
        $priceList = $data['price_list'] ?? null;
        $minQty = $data['min_qty'] ?? null;

        if ($price === null || ($hasCompare && $data['compare_at_price'] !== null && $compare === null)
            || ($groupCode !== null && (! is_string($groupCode) || $priceList !== null))
            || ($minQty !== null && ($groupCode === null && $priceList === null))
            || ($minQty !== null && (! is_int($minQty) || $minQty < 1 || $minQty > self::MAX_QTY))
            || ($hasCompare && $groupCode !== null)) {
            return 'invalid';
        }

        if ($priceList !== null) {
            return 'unknown_price_list';
        }

        $group = null;

        if ($groupCode !== null) {
            $group = $this->group($groupCode);

            if ($group === null) {
                return 'unknown_group';
            }
        }

        return ['sku' => $sku, 'price' => $price, 'has_compare' => $hasCompare, 'compare' => $compare, 'group' => $group, 'min_qty' => $minQty ?? 1];
    }

    /** A price as a JSON string with at most two decimals, 0.01 … 9 999 999.99; null otherwise. */
    private function kopecks(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/\A\d{1,7}(\.\d{1,2})?\z/', $value) !== 1) {
            return null;
        }

        $kopecks = Money::fromRubles($value);

        return $kopecks >= 1 ? $kopecks : null;
    }

    private function group(string $code): ?CustomerGroup
    {
        if (! array_key_exists($code, $this->groups)) {
            $this->groups[$code] = CustomerGroup::query()->where('code', $code)->first();
        }

        return $this->groups[$code];
    }

    /**
     * @param  array{product: int, variant: int|null}  $ids
     * @param  array{sku: string, price: int, has_compare: bool, compare: int|null, group: CustomerGroup|null, min_qty: int}  $row
     */
    private function transaction(array $ids, array $row, int $maxPercent): string
    {
        try {
            return DB::transaction(fn (): string => $this->apply($ids, $row, $maxPercent), 3);
        } catch (ValidationException|VariantException) {
            return 'invalid';
        }
    }

    /**
     * @param  array{product: int, variant: int|null}  $ids
     * @param  array{sku: string, price: int, has_compare: bool, compare: int|null, group: CustomerGroup|null, min_qty: int}  $row
     */
    private function apply(array $ids, array $row, int $maxPercent): string
    {
        $locked = $this->index->lock($ids, $row['sku']);

        if ($locked === null) {
            return 'not_found';
        }

        ['product' => $product, 'variant' => $variant] = $locked;

        if ($variant === null && $product->has_variants) {
            return 'is_card';
        }

        if ($product->isBundle() && $product->bundle_price_mode !== BundlePriceMode::Fixed) {
            return 'is_bundle_auto';
        }

        return $row['group'] === null
            ? $this->basePrice($product, $variant, $row, $maxPercent)
            : $this->groupPrice($variant ?? $product, $row['group'], $row['min_qty'], $row['price']);
    }

    /**
     * @param  array{sku: string, price: int, has_compare: bool, compare: int|null, group: CustomerGroup|null, min_qty: int}  $row
     */
    private function basePrice(Product $product, ?ProductVariant $variant, array $row, int $maxPercent): string
    {
        $unit = $variant ?? $product;
        $changes = [];
        $own = $unit->base_price === null ? null : Money::fromRubles((string) $unit->base_price);

        if ($own !== $row['price']) {
            $current = $own ?? Money::fromRubles((string) $product->base_price);

            if ($maxPercent > 0 && $current > 0 && abs($row['price'] - $current) * 100 > $current * $maxPercent) {
                return 'too_large';
            }

            $changes['base_price'] = Money::toRubles($row['price']);
        }

        if ($row['has_compare']) {
            $compare = $unit->compare_at_price === null ? null : Money::fromRubles((string) $unit->compare_at_price);

            if ($compare !== $row['compare']) {
                $changes['compare_at_price'] = $row['compare'] === null ? null : Money::toRubles($row['compare']);
            }
        }

        if ($changes === []) {
            return 'unchanged';
        }

        if ($variant !== null) {
            $this->variants->update($variant, $changes);
        } else {
            foreach ($changes as $column => $value) {
                $product->setAttribute($column, $value);
            }

            $product->save();
        }

        return 'ok';
    }

    /** The exact price (`min_qty` 1) or one tier of a group; the other rows of the set stay. */
    private function groupPrice(Product|ProductVariant $unit, CustomerGroup $group, int $minQty, int $price): string
    {
        $rows = [];

        foreach ($this->tiers->rows($unit, $group) as $row) {
            $rows[$row['min_qty']] = $row['price'];
        }

        if (isset($rows[$minQty]) && Money::fromRubles($rows[$minQty]) === $price) {
            return 'unchanged';
        }

        $rows[$minQty] = Money::toRubles($price);
        $this->tiers->replace($unit, $group, array_map(fn (int $qty, string $value): array => ['min_qty' => $qty, 'price' => $value], array_keys($rows), array_values($rows)));

        return 'ok';
    }
}
