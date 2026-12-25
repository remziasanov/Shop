<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\DeliveryState;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Orders\TrackingLink;

/**
 * TK-06: the delivery history a buyer sees: the unified state names, dates and cities only; never a text of the
 * service.
 */
final class ShipmentHistory
{
    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly TrackingLink $links,
    ) {}

    /**
     * @return array{state: string|null, storage_until: string|null, events: list<array{date: string, label: string, place: string|null}>, checked_at: string|null, url: string|null}|null
     */
    public function block(Order $order): ?array
    {
        if (! $this->features->tracking()) {
            return null;
        }

        $shipment = Shipment::query()->where('order_id', $order->id)->where('state', ShipmentState::Registered->value)
            ->where('environment', ShipmentEnvironment::Production->value)->latest('id')->first();

        if ($shipment === null || $shipment->tracking_number === null) {
            return null;
        }

        $events = $shipment->events()->reorder('happened_at', 'desc')->where('delivery_state', '!=', DeliveryState::Unknown->value)->limit(ShipmentTracker::MAX_EVENTS)->get();

        if ($events->isEmpty()) {
            return null;
        }

        $state = $shipment->delivery_state === DeliveryState::Unknown ? null : $shipment->delivery_state;

        return [
            'state' => $state?->label(),
            'storage_until' => $state === DeliveryState::Arrived ? $shipment->getAttribute('storage_until')?->format('d.m.Y') : null,
            'events' => array_values($events->map(fn (ShipmentEvent $e): array => ['date' => $e->happened_at->format('d.m.Y H:i'), 'label' => $e->delivery_state->label(), 'place' => $e->place])->all()),
            'checked_at' => $shipment->getAttribute('last_checked_at')?->format('d.m.Y H:i'),
            'url' => $this->links->for($order),
        ];
    }
}
