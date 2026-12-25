<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\Order;
use App\Models\OrderItem;

/**
 * The weight of an order (WD-05, WD-09): the snapshot of each position, or for positions without one (orders made
 * before the feature) the current data of the product, marked «по текущим данным».
 */
final class OrderWeight
{
    public function __construct(
        private readonly ItemMeasures $measures,
        private readonly ParcelEstimator $estimator,
    ) {}

    /**
     * @return array{parcel: Parcel, current: bool} `current` = some position had no snapshot
     */
    public function of(Order $order): array
    {
        $order->loadMissing(['items.product', 'items.variant']);
        $current = false;
        $lines = [];

        foreach ($order->items as $item) {
            /** @var OrderItem $item */
            $now = $this->measures->for($item->product, $item->variant);
            $snapshot = $item->weight_g !== null && $item->length_mm !== null && $item->width_mm !== null && $item->height_mm !== null;
            $current = $current || ! $snapshot;
            $lines[] = [
                'measure' => $snapshot
                    ? new ItemMeasure($item->weight_g, $item->length_mm, $item->width_mm, $item->height_mm, $now->weightSource, $now->dimensionsSource)
                    : $now,
                'qty' => $item->qty,
            ];
        }

        return ['parcel' => $this->estimator->combine($lines), 'current' => $current];
    }
}
