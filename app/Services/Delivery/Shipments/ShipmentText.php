<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\Shipment;

/** TK-10: the plain lines of a notice; the point comes from the snapshot of the order, never from a text of a service. */
final class ShipmentText
{
    /** @return list<string> */
    public function lines(Order $order, Shipment $shipment, bool $arrived): array
    {
        if (! $arrived) {
            return [__('shipments.notify.courier', ['carrier' => $shipment->carrier->label()])];
        }

        $point = OrderDelivery::query()->where('order_id', $order->id)->first()?->pickup_point;
        $address = implode(', ', array_filter([$point['city'] ?? null, $point['address'] ?? null]));
        $until = $shipment->getAttribute('storage_until');

        return array_values(array_filter([
            $address === '' ? __('shipments.notify.arrived_plain', ['carrier' => $shipment->carrier->label()]) : __('shipments.notify.arrived', ['address' => $address]),
            filled($point['work_time'] ?? null) ? __('shipments.notify.work_time', ['time' => $point['work_time']]) : null,
            $until === null ? null : __('shipments.notify.storage', ['date' => $until->format('d.m.Y')]),
        ]));
    }
}
