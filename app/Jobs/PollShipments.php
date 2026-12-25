<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CarrierCode;
use App\Services\Delivery\Shipments\ShipmentTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** TK-04: the statuses of the due shipments of one service; what does not fit in the step waits for the next run. */
class PollShipments implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    /**
     * @param  list<int>  $shipmentIds
     */
    public function __construct(
        public readonly string $carrier,
        public readonly array $shipmentIds,
    ) {}

    public function handle(ShipmentTracker $tracker): void
    {
        $code = CarrierCode::tryFrom($this->carrier);

        if ($code !== null) {
            $tracker->poll($code, $this->shipmentIds, microtime(true) + ShipmentTracker::STEP_SECONDS);
        }
    }
}
