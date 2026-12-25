<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\RunsStocktakeSteps;
use App\Services\Warehouse\StocktakePoster;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * IV-10: posts a large stocktake in batches of 200 lines.
 */
class PostStocktakeChunk implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use RunsStocktakeSteps;

    public function handle(StocktakePoster $poster): void
    {
        $this->continueWhile($poster->step($this->stocktakeId, microtime(true) + self::STEP_SECONDS));
    }

    public function failed(?Throwable $exception): void
    {
        $this->remember($exception);
    }
}
