<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Delivery\Shipments\ShipmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** SH-05: hands one shipment to the delivery service; one attempt, the claim in the service makes a repeat harmless. */
class RegisterShipment implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly int $shipmentId) {}

    public function handle(ShipmentService $shipments): void
    {
        $shipments->register($this->shipmentId);
    }

    public function failed(?Throwable $e): void
    {
        app(ShipmentService::class)->lost($this->shipmentId);
    }
}
