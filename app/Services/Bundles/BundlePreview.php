<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\AgeRestriction;
use App\Enums\BundlePriceMode;
use App\Models\BundleItem;
use App\Models\Product;
use App\Support\Money;

/**
 * BN-48: what the composition of the form would give, before it is saved, counted by the same services as the
 * storefront. Two queries (variants, products) whatever the number of rows.
 */
final class BundlePreview
{
    public function __construct(
        private readonly BundleLoader $loader,
        private readonly BundleAvailability $availability,
        private readonly BundlePricer $pricer,
    ) {}

    /**
     * @param  array<array-key, mixed>  $rows  form rows: unit «p:1» / «v:2», qty
     * @return array{quote: BundleQuote, sum: int|null, price: int|null, cost: int|null, untracked: bool}|null null without complete rows
     */
    public function run(array $rows, ?BundlePriceMode $mode, ?string $discount, ?string $basePrice, ?int $categoryId, ?AgeRestriction $age): ?array
    {
        $keys = [];

        foreach (array_slice(array_values($rows), 0, BundleFeatures::MAX_ITEMS_LIMIT) as $row) {
            $unit = is_array($row) ? (string) ($row['unit'] ?? '') : '';
            $qty = is_array($row) ? (int) ($row['qty'] ?? 0) : 0;

            if (preg_match('/^([pv]):(\d+)$/', $unit, $match) === 1 && $qty >= 1 && $qty <= BundleFeatures::MAX_PART_QTY) {
                $keys[] = [$match[1], (int) $match[2], $qty];
            }
        }

        if ($keys === []) {
            return null;
        }

        [$variants, $labels] = $this->loader->labelledVariants(array_values(array_map(fn (array $k): int => $k[1], array_filter($keys, fn (array $k): bool => $k[0] === 'v'))));
        $items = [];

        foreach ($keys as $position => [$kind, $id, $qty]) {
            $variant = $kind === 'v' ? $variants->get($id) : null;

            if ($kind === 'v' && $variant === null) {
                continue;
            }

            $items[] = (new BundleItem)->fill([
                'bundle_id' => 0, 'product_id' => $variant !== null ? $variant->product_id : $id,
                'variant_id' => $variant?->id, 'variant_key' => $variant->id ?? 0, 'qty' => $qty, 'sort_order' => $position,
            ]);
        }

        if ($items === []) {
            return null;
        }

        $rowsById = [0 => $items];
        $parts = $this->loader->assemble($rowsById, $this->loader->products($this->loader->productIds($rowsById)), $variants, $labels)[0];
        $bundle = (new Product)->forceFill(['category_id' => $categoryId, 'age_restriction' => $age?->value]);
        $quote = $this->availability->evaluate($bundle, $parts);
        $sum = $this->pricer->retailSum($parts);
        $mode ??= BundlePriceMode::Percent;
        $price = $mode === BundlePriceMode::Fixed
            ? self::kopecks($basePrice)
            : $this->pricer->calculate($mode, self::decimal($discount), $sum);
        $untracked = array_filter($parts, fn (BundlePart $part): bool => $part->unit() !== null && $part->unit()->stock_qty === null) !== [];

        return ['quote' => $quote, 'sum' => $sum, 'price' => $price, 'cost' => $this->pricer->cost($parts), 'untracked' => $untracked];
    }

    /** A form value that may be half typed; null when it is not an amount. */
    private static function decimal(?string $value): ?string
    {
        $value = str_replace(',', '.', trim((string) $value));

        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value) === 1 ? $value : null;
    }

    private static function kopecks(?string $value): ?int
    {
        $value = self::decimal($value);

        return $value === null ? null : Money::fromRubles($value);
    }
}
