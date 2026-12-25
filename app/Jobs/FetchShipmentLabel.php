<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Delivery\Shipments\ShipmentLabels;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** SH-08: the label of one shipment; queues itself again while the service has not made it, five times at most. */
class FetchShipmentLabel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly int $shipmentId) {}

    public function handle(ShipmentLabels $labels): void
    {
        $labels->fetch($this->shipmentId);
    }
}
