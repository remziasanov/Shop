<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Cart\QuickOrderUploads;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * QO-03: one step of a large quick order file; queues the next one itself.
 */
class ProcessQuickOrderFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public int $uploadId) {}

    public function handle(QuickOrderUploads $uploads): void
    {
        if ($uploads->process($this->uploadId)) {
            self::dispatch($this->uploadId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(QuickOrderUploads::class)->fail($this->uploadId);
    }
}
