<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Delivery\Shipments\ShipmentFollowUps;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** NF-128: what `shop:delivery` finishes for the shipments, in one step of at most 25 seconds. */
class RunShipmentFollowUps implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public function handle(ShipmentFollowUps $followUps): void
    {
        // A request started before the step ends still fits in the timeout of the job.
        $followUps->run(microtime(true) + 20);
    }
}
