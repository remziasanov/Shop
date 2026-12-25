<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Delivery\PickupSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * PP-04: one link of the synchronisation of a service: portions for up to {@see PickupSync::STEP_SECONDS} seconds, then
 * the next link. A lost job is continued by `shop:delivery`.
 */
class SyncPickupPoints implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public int $runId) {}

    public function handle(PickupSync $sync): void
    {
        if ($sync->step($this->runId, microtime(true) + PickupSync::STEP_SECONDS)) {
            self::dispatch($this->runId);
        }
    }
}
