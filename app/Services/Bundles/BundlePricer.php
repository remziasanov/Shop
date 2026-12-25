<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundlePriceMode;
use App\Enums\RoundingScope;
use App\Enums\RoundingStep;
use App\Models\CustomerGroup;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PricingConfig;
use App\Services\Pricing\Rounding;
use App\Services\Pricing\ViewerPrices;
use App\Settings\PricingSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * BN-17, BN-18, BN-22: the money of a bundle, in kopecks. The retail sum of the parts uses their final prices (rules
 * applied, no group); rules never apply to the bundle itself (D-330).
 */
final class BundlePricer
{
    public function __construct(
        private readonly Rounding $rounding,
        private readonly PricingSettings $pricing,
    ) {}

    /**
     * Retail sum of the composition, null when a part is gone.
     *
     * @param  list<BundlePart>  $parts
     */
    public function retailSum(array $parts): ?int
    {
        $sum = 0;

        foreach ($parts as $part) {
            $unit = $part->unit();

            if ($unit === null) {
                return null;
            }

            $sum += Money::fromRubles((string) $unit->final_price) * $part->qty;
        }

        return $parts === [] ? null : $sum;
    }

    /**
     * The viewer's sum of the composition (BN-20): each part at the viewer's price of one piece.
     *
     * @param  list<BundlePart>  $parts
     * @return array{int, list<int>} the sum and the price of one piece per part
     */
    public function viewerSum(array $parts, ViewerPrices $prices, CustomerGroup $group, ?PriceBook $book): array
    {
        $sum = 0;
        $each = [];

        foreach ($parts as $part) {
            $unit = $part->unit();
            $price = $unit === null ? 0 : $prices->for($unit, $group, $book)->unit;
            $each[] = $price;
            $sum += $price * $part->qty;
        }

        return [$sum, $each];
    }

    /**
     * The calculated price of the modes «percent» and «amount», null for a fixed price or an unknown sum.
     */
    public function calculate(?BundlePriceMode $mode, ?string $discount, ?int $sum): ?int
    {
        if ($sum === null || $mode === null || $mode === BundlePriceMode::Fixed) {
            return null;
        }

        $discount ??= '0';

        if ($mode === BundlePriceMode::Percent) {
            $off = (int) bcadd(bcdiv(bcmul((string) $sum, $discount, 4), '100', 6), '0.5', 0);
        } else {
            $off = Money::fromRubles($discount);
        }

        $price = max($sum - $off, 0);
        $config = PricingConfig::fromSettings($this->pricing);

        // Like the calculator: an unchanged price is rounded only when rounding applies to every price.
        if ($config->step !== RoundingStep::None && ($off > 0 || $config->scope === RoundingScope::All)) {
            $price = $this->rounding->apply($price, $config->step, $config->direction, $config->psychological);
        }

        return max($price, 1);
    }

    /**
     * BN-22: the purchase price of the composition, null when any part has none.
     *
     * @param  list<BundlePart>  $parts
     */
    public function cost(array $parts): ?int
    {
        return $this->total(array_map(fn (BundlePart $part): array => [$part->variant->cost_price ?? $part->product?->cost_price, $part->qty], $parts));
    }

    /**
     * {@see cost()} of several bundles in one query, for a caller that needs nothing else of their parts.
     *
     * @param  list<int>  $bundleIds
     * @return array<int, int|null>
     */
    public function costs(array $bundleIds): array
    {
        $rows = [];
        $found = DB::table('bundle_items as i')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->whereIn('i.bundle_id', $bundleIds)
            ->get(['i.bundle_id', 'i.qty', 'p.cost_price as product_cost', 'v.cost_price as variant_cost']);

        foreach ($found as $row) {
            $rows[(int) $row->bundle_id][] = [$row->variant_cost ?? $row->product_cost, (int) $row->qty];
        }

        return array_map(fn (array $list): ?int => $this->total($list), $rows);
    }

    /**
     * @param  list<array{0: mixed, 1: int}>  $rows  [purchase price of a unit, quantity]
     */
    private function total(array $rows): ?int
    {
        $sum = 0;

        foreach ($rows as [$cost, $qty]) {
            if ($cost === null) {
                return null;
            }

            $sum += Money::fromRubles((string) $cost) * $qty;
        }

        return $rows === [] ? null : $sum;
    }
}
