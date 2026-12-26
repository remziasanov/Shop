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
        $sum = 0;

        foreach ($parts as $part) {
            $part->assertResolved();
            $cost = $part->variant->cost_price ?? $part->product?->cost_price;

            if ($cost === null) {
                return null;
            }

            $sum += Money::fromRubles((string) $cost) * $part->qty;
        }

        return $parts === [] ? null : $sum;
    }
}
