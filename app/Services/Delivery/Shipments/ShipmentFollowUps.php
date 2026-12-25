<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\ShipmentState;
use App\Jobs\RegisterShipment;
use App\Models\Shipment;
use App\Services\Delivery\DeliveryFeatures;

/**
 * NF-128: the work of the shipments that no click starts: lost hand-overs, asynchronous registrations (SH-05), numbers
 * typed by hand (TK-01), held notices (TK-10) and delayed status changes (TK-09).
 */
final class ShipmentFollowUps
{
    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly ShipmentService $shipments,
        private readonly ShipmentTracker $tracker,
        private readonly ShipmentNotifier $notifier,
        private readonly ShipmentAutomation $automation,
    ) {}

    public function run(float $deadline): void
    {
        if ($this->features->shipments()) {
            // Never claimed: the job was lost, or the limit of the service was reached.
            Shipment::query()->where('state', ShipmentState::Requested->value)->whereNull('requested_at')
                ->where('created_at', '<', now()->subMinutes(2))->orderBy('id')->limit(5)->pluck('id')
                ->each(fn (mixed $id) => RegisterShipment::dispatch((int) $id));

            Shipment::query()->where('state', ShipmentState::Requested->value)->whereNull('carrier_ref')
                ->where('requested_at', '<', now()->subMinutes(ShipmentService::LOST_MINUTES))->pluck('id')
                ->each(fn (mixed $id) => $this->shipments->lost((int) $id));

            foreach (Shipment::query()->where('state', ShipmentState::Requested->value)->whereNotNull('carrier_ref')->whereNull('tracking_stopped_at')->orderBy('updated_at')->limit(10)->get() as $shipment) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $shipment->touch();
                $this->shipments->followRegistration($shipment);
            }
        }

        if ($this->features->tracking()) {
            $this->tracker->adoptManual();
            $this->notifier->pending($deadline);
            $this->automation->sweep($deadline);
        }
    }
}
