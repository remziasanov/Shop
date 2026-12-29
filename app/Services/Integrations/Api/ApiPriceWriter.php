<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Exceptions\VariantException;
use App\Models\ApiToken;
use App\Models\CustomerGroup;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\B2b\PriceLists\PriceListRows;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Pricing\PriceTierService;
use App\Services\Users\PermissionService;
use App\Services\Variants\VariantService;
use App\Settings\IntegrationSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * API-08: prices, one transaction per row. Without a group the base price changes as an import row in «prices and stock
 * only» mode does (the model or VariantService, so the final price, history and card aggregates follow); with a group
 * the exact price or a tier goes through {@see PriceTierService}. Prices come as JSON strings only: no value ever passes
 * through a binary fraction (NF-180). With `price_list` (CP-11) the row of that price list is added or updated, or removed
 * by `"price": null`; it needs contract prices on and a token issued by a staff member with `price_lists.manage`.
 */
final class ApiPriceWriter
{
    private const MAX_QTY = 999999999;

    /** @var array<string, CustomerGroup|null> */
    private array $groups = [];

    /** @var array<string, int|null> */
    private array $priceLists = [];

    private bool $mayWriteLists = false;

    public function __construct(
        private readonly ApiSkuIndex $index,
        private readonly PriceChangeContext $context,
        private readonly PriceTierService $tiers,
        private readonly VariantService $variants,
        private readonly ApiIndexNow $indexNow,
        private readonly PriceListRows $listRows,
        private readonly ContractPrices $contracts,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  list<mixed>  $rows
     */
    public function write(ApiToken $token, array $rows, ApiWriteBudget $budget): ApiWriteResult
    {
        $units = $this->index->find(array_values(array_filter(array_map(ApiSkuIndex::skuOf(...), $rows), fn (?string $sku): bool => $sku !== null)));
        $maxPercent = app(IntegrationSettings::class)->api_max_price_change_percent;
        // CP-11: price list rows only for a token of a staff member who may manage price lists.
        $author = $token->createdBy;
        $this->mayWriteLists = $author !== null && $this->permissions->allows($author, 'price_lists.manage');

        return $this->context->run(PriceChangeSource::Api, null, function () use ($rows, $budget, $units, $maxPercent): ApiWriteResult {
            $items = [];
            $changed = [];
            // A price list price is not public, so search engines are not told about it.
            $public = [];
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

                    if ($parsed['list'] === null) {
                        $public[] = $ids['product'];
                    }
                }

                $items[] = ['sku' => $parsed['sku'], 'result' => $result];
            }

            $this->indexNow->queue($public);

            return new ApiWriteResult($items, count($changed), $complete);
        }, apiTokenId: $token->id);
    }

    /**
     * The checked row, or the result that refuses it.
     *
     * @return array{sku: string, price: int|null, has_compare: bool, compare: int|null, group: CustomerGroup|null, list: int|null, min_qty: int}|string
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

        // CP-11: only a price list row may be removed with «null».
        $removes = $priceList !== null && array_key_exists('price', $data) && $data['price'] === null;

        if (($price === null && ! $removes) || ($hasCompare && $data['compare_at_price'] !== null && $compare === null)
            || ($groupCode !== null && (! is_string($groupCode) || $priceList !== null))
            || ($minQty !== null && ($groupCode === null && $priceList === null))
            || ($minQty !== null && (! is_int($minQty) || $minQty < 1 || $minQty > self::MAX_QTY))
            || ($hasCompare && ($groupCode !== null || $priceList !== null))) {
            return 'invalid';
        }

        $list = null;

        if ($priceList !== null) {
            if (! is_string($priceList) || $priceList === '') {
                return 'invalid';
            }

            // Before the lookup: a token without the right must not learn which codes exist.
            if (! $this->mayWriteLists) {
                return 'forbidden_price_list';
            }

            $list = $this->priceList($priceList);

            if ($list === null) {
                return 'unknown_price_list';
            }
        }

        $group = null;

        if ($groupCode !== null) {
            $group = $this->group($groupCode);

            if ($group === null) {
                return 'unknown_group';
            }
        }

        return ['sku' => $sku, 'price' => $price, 'has_compare' => $hasCompare, 'compare' => $compare, 'group' => $group, 'list' => $list, 'min_qty' => $minQty ?? 1];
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

    /** The id of a price list by its code; none while contract prices are off (CP-01). */
    private function priceList(string $code): ?int
    {
        $key = mb_strtolower($code);

        if (! array_key_exists($key, $this->priceLists)) {
            $id = $this->contracts->enabled() ? PriceList::query()->whereRaw('lower(code) = ?', [$key])->value('id') : null;
            $this->priceLists[$key] = $id === null ? null : (int) $id;
        }

        return $this->priceLists[$key];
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
     * @param  array{sku: string, price: int|null, has_compare: bool, compare: int|null, group: CustomerGroup|null, list: int|null, min_qty: int}  $row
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
     * @param  array{sku: string, price: int|null, has_compare: bool, compare: int|null, group: CustomerGroup|null, list: int|null, min_qty: int}  $row
     */
    private function apply(array $ids, array $row, int $maxPercent): string
    {
        $locked = $this->index->lock($ids, $row['sku']);

        if ($locked === null) {
            return 'not_found';
        }

        ['product' => $product, 'variant' => $variant] = $locked;

        // CP-06: a row of the card applies to its variants without rows of their own, and a bundle may have any price.
        if ($row['list'] !== null) {
            return $this->listPrice($row['list'], $product, $variant, $row['min_qty'], $row['price']);
        }

        if ($variant === null && $product->has_variants) {
            return 'is_card';
        }

        if ($product->isBundle() && $product->bundle_price_mode !== BundlePriceMode::Fixed) {
            return 'is_bundle_auto';
        }

        // Only a price list row may come without a price.
        if ($row['price'] === null) {
            return 'invalid';
        }

        return $row['group'] === null
            ? $this->basePrice($product, $variant, $row, $row['price'], $maxPercent)
            : $this->groupPrice($variant ?? $product, $row['group'], $row['min_qty'], $row['price']);
    }

    private function listPrice(int $listId, Product $product, ?ProductVariant $variant, int $minQty, ?int $price): string
    {
        $result = 'unchanged';
        $this->listRows->within($listId, function (PriceList $list) use ($product, $variant, $minQty, $price, &$result): bool {
            $result = $this->listRows->put($list, $product->id, $variant?->id, $minQty, $price);

            return $result === 'ok';
        });

        return $result === 'limit' ? 'price_list_full' : $result;
    }

    /**
     * @param  array{sku: string, price: int|null, has_compare: bool, compare: int|null, group: CustomerGroup|null, list: int|null, min_qty: int}  $row
     */
    private function basePrice(Product $product, ?ProductVariant $variant, array $row, int $price, int $maxPercent): string
    {
        $unit = $variant ?? $product;
        $changes = [];
        $own = $unit->base_price === null ? null : Money::fromRubles((string) $unit->base_price);

        if ($own !== $price) {
            $current = $own ?? Money::fromRubles((string) $product->base_price);

            if ($maxPercent > 0 && $current > 0 && abs($price - $current) * 100 > $current * $maxPercent) {
                return 'too_large';
            }

            $changes['base_price'] = Money::toRubles($price);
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
