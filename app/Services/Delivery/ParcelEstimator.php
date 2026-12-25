<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\DeliverySettings;

/**
 * WD-04: weight = sum of unit weight times quantity plus the packaging; size = a «stack» estimate (longest side, widest
 * side, summed thickness). An estimate, not a packing: a staff member corrects it in the shipment.
 */
final class ParcelEstimator
{
    public function __construct(
        private readonly ItemMeasures $measures,
        private readonly DeliverySettings $settings,
    ) {}

    /**
     * @param  iterable<array{product: Product|null, variant: ProductVariant|null, qty: int}>  $lines
     */
    public function estimate(iterable $lines): Parcel
    {
        $measured = [];

        foreach ($lines as $line) {
            $measured[] = ['measure' => $this->measures->for($line['product'], $line['variant']), 'qty' => $line['qty']];
        }

        return $this->combine($measured);
    }

    /**
     * @param  list<array{measure: ItemMeasure, qty: int}>  $lines
     */
    public function combine(array $lines): Parcel
    {
        $weight = $this->settings->package_weight_g;
        $length = $width = $height = 0;
        $estimated = false;

        foreach ($lines as ['measure' => $measure, 'qty' => $qty]) {
            $sides = [$measure->lengthMm, $measure->widthMm, $measure->heightMm];
            rsort($sides);

            $weight += $measure->weightG * $qty;
            $length = max($length, $sides[0]);
            $width = max($width, $sides[1]);
            $height += $sides[2] * $qty;
            $estimated = $estimated || $measure->isEstimate();
        }

        $sides = [$length, $width, $height];
        rsort($sides);

        return new Parcel($weight, $sides[0], $sides[1], $sides[2], $estimated);
    }
}
