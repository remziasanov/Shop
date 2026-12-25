<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\RunsStocktakeSteps;
use App\Services\Warehouse\StocktakeSnapshot;
use App\Settings\WarehouseSettings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * IV-04: takes the snapshot of a large stocktake in chunks.
 */
class BuildStocktakeSnapshot implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use RunsStocktakeSteps;

    public function handle(StocktakeSnapshot $snapshot): void
    {
        // IV-01: nothing is read while the feature is off; the page offers to finish once it is on again.
        if (! app(WarehouseSettings::class)->stocktaking_enabled) {
            return;
        }

        $this->continueWhile($snapshot->step($this->stocktakeId, microtime(true) + self::STEP_SECONDS));
    }

    public function failed(?Throwable $exception): void
    {
        $this->remember($exception);
    }
}
