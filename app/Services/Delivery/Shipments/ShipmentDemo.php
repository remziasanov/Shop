<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryState;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * NF-136: finished demo shipments of the test service with their history. Their tracking is stopped, so nothing ever
 * asks about them.
 */
final class ShipmentDemo
{
    /** @param  string|null  $number  the number the order already carries */
    public function create(int $orderId, ?string $number, CarbonInterface $registered): void
    {
        $delivered = $registered->copy()->addDays(3);
        $shipment = new Shipment([
            'uuid' => (string) Str::uuid(), 'order_id' => $orderId, 'carrier' => CarrierCode::Fake, 'environment' => ShipmentEnvironment::Production,
            'tracking_number' => $number ?? 'DEMOSH'.str_pad((string) $orderId, 8, '0', STR_PAD_LEFT), 'service' => CarrierService::Courier,
            'weight_g' => 1000, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 100,
        ]);
        $shipment->forceFill([
            'state' => ShipmentState::Registered, 'registered_at' => $registered, 'delivery_state' => DeliveryState::Delivered,
            'delivery_state_at' => $delivered, 'last_checked_at' => $delivered, 'tracking_stopped_at' => $delivered,
        ])->save();

        foreach ([0 => DeliveryState::Accepted, 1 => DeliveryState::InTransit, 3 => DeliveryState::Delivered] as $days => $state) {
            ShipmentEvent::query()->create([
                'shipment_id' => $shipment->id, 'delivery_state' => $state, 'code' => 'DEMO_'.strtoupper($state->value),
                'place' => 'Казань', 'happened_at' => $registered->copy()->addDays($days),
            ]);
        }
    }
}
