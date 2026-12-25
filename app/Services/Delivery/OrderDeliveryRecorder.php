<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PickupPoint;
use App\Services\Sales\DeliveryOption;
use App\Support\Money;

/**
 * Writes the delivery data of an order (DL-12), inside the transaction of the order. Only the order services call it.
 */
final class OrderDeliveryRecorder
{
    public function __construct(private readonly PickupPointSearch $points) {}

    /**
     * @param  PickupPoint|null  $point  the chosen point of a pickup method; a point already on the order that is not
     *                                   passed here again stays while the method, city and service stay
     */
    public function record(
        Order $order,
        DeliveryOption $option,
        Destination $destination,
        DeliveryPrice $quote,
        ?Parcel $parcel,
        DeliveryPriceSource $source,
        bool $confirmed,
        ?PickupPoint $point = null,
    ): OrderDelivery {
        $row = OrderDelivery::query()->where('order_id', $order->id)->first() ?? new OrderDelivery(['order_id' => $order->id]);

        $same = $row->method_code === $option->key && $row->region_code === $destination->regionCode && $row->city_key === $destination->cityKey;
        $keepsPoint = $point === null && $same;

        if ($point !== null) {
            $row->forceFill([
                'pickup_point_id' => $point->id,
                'pickup_point_code' => $point->code,
                'pickup_point' => $this->points->snapshot($point),
                'pickup_point_gone_at' => null,
            ]);
        } elseif (! $keepsPoint) {
            $row->forceFill(['pickup_point_id' => null, 'pickup_point_code' => null, 'pickup_point' => null, 'pickup_point_gone_at' => null]);
        }

        $row->forceFill([
            'order_id' => $order->id,
            'kind' => $option->kind,
            'method_code' => $option->key,
            'carrier' => $option->carrier?->carrier,
            'service' => $option->carrier?->service,
            // A save that only changes the price must not lose what the service said for the same method and city.
            'tariff_code' => $quote->tariffCode ?? ($same ? $row->tariff_code : null),
            'tariff_name' => $quote->tariffName ?? ($same ? $row->tariff_name : null),
            'carrier_city_code' => $quote->carrierCityCode ?? ($same ? $row->carrier_city_code : null),
            'carrier_price' => $quote->carrierPrice === null ? ($same ? $row->carrier_price : null) : Money::toRubles($quote->carrierPrice),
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

    /**
     * SH-03: an order of a fixed method sent by a delivery service gets the destination the staff member typed, so the
     * shipment has a place to go. The price of the order is not touched.
     */
    public function forShipment(Order $order, Destination $destination, CarrierCode $carrier, CarrierService $service): OrderDelivery
    {
        // A row an earlier, refused shipment left is corrected in place.
        $row = OrderDelivery::query()->where('order_id', $order->id)->first() ?? new OrderDelivery(['order_id' => $order->id]);

        if ($row->city_key !== $destination->cityKey || $row->region_code !== $destination->regionCode) {
            $row->forceFill(['pickup_point_id' => null, 'pickup_point_code' => null, 'pickup_point' => null, 'pickup_point_gone_at' => null]);
        }

        $row->forceFill([
            'order_id' => $order->id,
            'kind' => DeliveryKind::Carrier,
            'method_code' => '',
            'carrier' => $carrier,
            'service' => $service,
            'region_code' => $destination->regionCode,
            'city' => $destination->city,
            'city_key' => $destination->cityKey,
            'postal_code' => $destination->postalCode,
            'price_source' => DeliveryPriceSource::Manager,
            'price_confirmed' => true,
        ])->save();
        $order->setRelation('delivery', $row);

        return $row;
    }

    /** SH-03: another pickup point chosen in the shipment form. */
    public function replacePoint(Order $order, PickupPoint $point): void
    {
        OrderDelivery::query()->where('order_id', $order->id)->firstOrFail()->forceFill([
            'pickup_point_id' => $point->id,
            'pickup_point_code' => $point->code,
            'pickup_point' => $this->points->snapshot($point),
            'pickup_point_gone_at' => null,
        ])->save();
        $order->unsetRelation('delivery');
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
        OrderDelivery::query()->whereIn('order_id', $orderIds)->update(['postal_code' => null, 'pickup_point' => null, 'pickup_point_id' => null, 'pickup_point_code' => null]);
    }

    /**
     * PP-10: the points closed; orders still «Новый» or «Подтверждён» are marked, once. Their status is not changed.
     *
     * @param  list<int>  $pointIds
     */
    public function markPointsGone(array $pointIds): void
    {
        OrderDelivery::query()->whereIn('pickup_point_id', $pointIds)->whereNull('pickup_point_gone_at')
            ->whereIn('order_id', Order::query()->select('id')->whereIn('status', [OrderStatus::New->value, OrderStatus::Confirmed->value]))
            ->update(['pickup_point_gone_at' => now()]);
    }

    /** The method changed to one without delivery data (fixed). */
    public function forget(Order $order): void
    {
        OrderDelivery::query()->where('order_id', $order->id)->delete();
        $order->setRelation('delivery', null);
    }
}
