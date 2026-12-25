<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\DeliveryPriceSource;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Services\Sales\DeliveryOption;
use App\Support\Money;

/**
 * Writes the delivery data of an order (DL-12), inside the transaction of the order. Only the order services call it.
 */
final class OrderDeliveryRecorder
{
    public function record(
        Order $order,
        DeliveryOption $option,
        Destination $destination,
        DeliveryPrice $quote,
        ?Parcel $parcel,
        DeliveryPriceSource $source,
        bool $confirmed,
    ): OrderDelivery {
        $row = OrderDelivery::query()->where('order_id', $order->id)->first() ?? new OrderDelivery(['order_id' => $order->id]);

        $row->forceFill([
            'order_id' => $order->id,
            'kind' => $option->kind,
            'method_code' => $option->key,
            'zone_id' => $quote->zoneId,
            'zone_name' => $quote->zoneName,
            'region_code' => $destination->regionCode,
            'city' => $destination->city,
            'city_key' => $destination->cityKey,
            'postal_code' => $destination->postalCode,
            'weight_g' => $parcel?->weightG,
            'length_mm' => $parcel?->lengthMm,
            'width_mm' => $parcel?->widthMm,
            'height_mm' => $parcel?->heightMm,
            'calculated_price' => $quote->calculatedPrice === null ? null : Money::toRubles($quote->calculatedPrice),
            'price_source' => $source,
            'price_confirmed' => $confirmed,
            'days_min' => $quote->daysMin,
            'days_max' => $quote->daysMax,
            'calculated_at' => now(),
        ])->save();

        $order->setRelation('delivery', $row);

        return $row;
    }

    /** DL-13: a staff member confirms the price as it stands; only the mark changes. */
    public function confirm(Order $order): void
    {
        OrderDelivery::query()->where('order_id', $order->id)->update(['price_confirmed' => true, 'updated_at' => now()]);
        $order->unsetRelation('delivery');
    }

    /**
     * NF-133: the index and the pickup point lead to the person; region, city, weight and sums stay.
     *
     * @param  list<int>  $orderIds
     */
    public function anonymize(array $orderIds): void
    {
        OrderDelivery::query()->whereIn('order_id', $orderIds)->update(['postal_code' => null, 'pickup_point' => null]);
    }

    /** The method changed to one without delivery data (fixed). */
    public function forget(Order $order): void
    {
        OrderDelivery::query()->where('order_id', $order->id)->delete();
        $order->setRelation('delivery', null);
    }
}
