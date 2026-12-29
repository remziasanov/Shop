<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Services\Integrations\Exchange\ExchangeOrdersExports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * IX-09, NF-175: one order export file (at most 20 s of reading; what is left goes to the next job).
 */
class ExportExchangeOrders implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public int $exportId, public int $waits = 0) {}

    public function handle(ExchangeOrdersExports $exports): void
    {
        $exports->build($this->exportId, $this->waits);
    }

    public function failed(Throwable $exception): void
    {
        $export = Export::query()->find($this->exportId);

        // build() records its own failures; this covers timeouts and worker crashes.
        if ($export !== null && $export->status !== ExportStatus::Failed && $export->status !== ExportStatus::Completed) {
            app(ExchangeOrdersExports::class)->fail($export, $exception);
        }
    }
}
