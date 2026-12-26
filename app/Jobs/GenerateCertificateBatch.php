<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CertificateBatchStatus;
use App\Models\GiftCertificateBatch;
use App\Services\Certificates\CertificateBatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * GC-06, NF-150: the certificates of a batch, at most ~25 seconds a job, then the next job continues.
 */
class GenerateCertificateBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    private const BUDGET = 25;

    public function __construct(public int $batchId) {}

    public function handle(CertificateBatchService $batches): void
    {
        if (! $batches->run($this->batchId, microtime(true) + self::BUDGET)) {
            self::dispatch($this->batchId);
        }
    }

    public function failed(Throwable $exception): void
    {
        GiftCertificateBatch::query()->whereKey($this->batchId)->update(['status' => CertificateBatchStatus::Failed->value]);
    }
}
