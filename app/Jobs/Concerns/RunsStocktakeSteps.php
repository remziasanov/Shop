<?php

declare(strict_types=1);

namespace App\Jobs\Concerns;

use App\Models\Stocktake;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Shared body of the stocktake jobs (NF-108): one link of a chain works for up to 25 s and queues the next one while
 * work remains. The services are idempotent under the lock of the document, so a repeated or parallel run is harmless;
 * uniqueness until processing only keeps the queue short and lets a job queue its own continuation.
 */
trait RunsStocktakeSteps
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const STEP_SECONDS = 25.0;

    public int $tries = 3;

    public int $timeout = 40;

    /** Seconds the unique lock of a lost job lives. */
    public int $uniqueFor = 120;

    public function __construct(public int $stocktakeId) {}

    public function uniqueId(): string
    {
        return (string) $this->stocktakeId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    protected function continueWhile(bool $done): void
    {
        if (! $done) {
            static::dispatch($this->stocktakeId);
        }
    }

    /**
     * Retries are exhausted: keep the reason on the document; the page offers the browser fallback.
     */
    protected function remember(?Throwable $exception): void
    {
        if ($exception !== null) {
            DB::table((new Stocktake)->getTable())->where('id', $this->stocktakeId)
                ->update(['error' => mb_substr($exception->getMessage(), 0, 500)]);
        }
    }
}
