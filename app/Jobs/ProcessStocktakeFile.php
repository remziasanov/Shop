<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ImportFileException;
use App\Jobs\Concerns\RunsStocktakeSteps;
use App\Services\Warehouse\StocktakeException;
use App\Services\Warehouse\StocktakeFileReader;
use App\Settings\WarehouseSettings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * IV-07: reads the file of counted quantities in chunks of 500 rows.
 */
class ProcessStocktakeFile implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use RunsStocktakeSteps;

    public function handle(StocktakeFileReader $reader): void
    {
        // IV-01: nothing is read while the feature is off; the page offers to finish once it is on again.
        if (! app(WarehouseSettings::class)->stocktaking_enabled) {
            return;
        }

        try {
            $this->continueWhile($reader->step($this->stocktakeId, microtime(true) + self::STEP_SECONDS));
        } catch (ImportFileException|StocktakeException $e) {
            // The file itself is bad: retrying would not help.
            $reader->abort($this->stocktakeId, $e->getMessage());
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(StocktakeFileReader::class)->abort($this->stocktakeId, $exception?->getMessage() ?? __('stocktaking.errors.failed'));
    }
}
