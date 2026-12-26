<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\AgeRestriction;
use App\Enums\BundleChoiceMode;
use App\Enums\BundlePriceMode;
use App\Models\BundleItem;
use App\Models\Product;
use App\Support\Money;

/**
 * BN-48: what the composition of the form would give, before it is saved, counted by the same services as the
 * storefront. Two queries (variants, products) whatever the number of rows, one more for choosable rows.
 */
final class BundlePreview
{
    public function __construct(
        private readonly BundleLoader $loader,
        private readonly BundleAvailability $availability,
        private readonly BundlePricer $pricer,
        private readonly BundleFeatures $features,
    ) {}

    /**
     * @param  array<array-key, mixed>  $rows  form rows: unit «p:1» / «v:2», qty
     * @return array{quote: BundleQuote, sum: int|null, price: int|null, cost: array{int, int}|null, untracked: bool}|null null without complete rows
     */
    public function run(array $rows, ?BundlePriceMode $mode, ?string $discount, ?string $basePrice, ?int $categoryId, ?AgeRestriction $age): ?array
    {
        $keys = [];

        foreach (array_slice(array_values($rows), 0, BundleFeatures::MAX_ITEMS_LIMIT) as $row) {
            $unit = is_array($row) ? (string) ($row['unit'] ?? '') : '';
            $qty = is_array($row) ? (int) ($row['qty'] ?? 0) : 0;

            if (preg_match('/^([pvc]):(\d+)$/', $unit, $match) === 1 && $qty >= 1 && $qty <= BundleFeatures::MAX_PART_QTY) {
                $choiceMode = BundleChoiceMode::tryFrom((string) ($row['choice'] ?? '')) ?? BundleChoiceMode::Any;
                $keys[] = [$match[1], (int) $match[2], $qty, $choiceMode, array_values(array_map('intval', (array) ($row['variants'] ?? [])))];
            }
        }

        if ($keys === []) {
            return null;
        }

        $fixed = array_values(array_map(fn (array $k): int => $k[1], array_filter($keys, fn (array $k): bool => $k[0] === 'v')));
        // With the choice off a «c:» row has no options and the preview says so.
        $cards = $this->features->choiceAllowed() ? array_values(array_map(fn (array $k): int => $k[1], array_filter($keys, fn (array $k): bool => $k[0] === 'c'))) : [];
        [$variants, $labels, $axes] = $this->loader->labelledVariants($fixed, $cards);
        $items = [];

        foreach ($keys as $position => [$kind, $id, $qty, $choice, $listed]) {
            $variant = $kind === 'v' ? $variants->get($id) : null;

            if ($kind === 'v' && $variant === null) {
                continue;
            }

            $item = (new BundleItem)->fill([
                'bundle_id' => 0, 'product_id' => $variant !== null ? $variant->product_id : $id,
                'variant_id' => $variant?->id, 'variant_key' => $variant->id ?? 0, 'qty' => $qty, 'sort_order' => $position,
            ]);

            if ($kind === 'c') {
                $item->forceFill(['choice' => $choice->isOpen() ? $choice : BundleChoiceMode::Any]);
                $item->choiceList = $choice === BundleChoiceMode::List ? $listed : null;
            }

            $items[] = $item;
        }

        if ($items === []) {
            return null;
        }

        $rowsById = [0 => $items];
        $parts = $this->loader->assemble($rowsById, $this->loader->products($this->loader->productIds($rowsById)), $variants, $labels, $axes)[0];
        $bundle = (new Product)->forceFill(['category_id' => $categoryId, 'age_restriction' => $age?->value]);
        $quote = $this->availability->evaluate($bundle, $parts);
        $base = BundleChoice::base($parts, $this->features->choicePriceBase());
        $sum = $base === null ? null : $this->pricer->retailSum($base);
        $mode ??= BundlePriceMode::Percent;
        $price = $mode === BundlePriceMode::Fixed
            ? self::kopecks($basePrice)
            : $this->pricer->calculate($mode, self::decimal($discount), $sum);
        $untracked = false;

        foreach ($parts as $part) {
            foreach ($part->isOpen() ? $part->options : [$part] as $option) {
                $untracked = $untracked || ($option->unit() !== null && $option->unit()->stock_qty === null);
            }
        }

        return ['quote' => $quote, 'sum' => $sum, 'price' => $price, 'cost' => $this->costs($parts), 'untracked' => $untracked];
    }

    /**
     * BN-22, BN-61: the purchase price, a range when the choice changes it; null when a part or a variant has none.
     *
     * @param  list<BundlePart>  $parts
     * @return array{int, int}|null
     */
    private function costs(array $parts): ?array
    {
        $min = 0;
        $max = 0;

        foreach ($parts as $part) {
            $costs = [];

            foreach ($part->isOpen() ? $part->options : [$part] as $option) {
                $cost = $this->pricer->cost([$option]);

                if ($cost === null) {
                    return null;
                }

                $costs[] = $cost;
            }

            if ($costs === []) {
                return null;
            }

            $min += min($costs);
            $max += max($costs);
        }

        return $parts === [] ? null : [$min, $max];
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
