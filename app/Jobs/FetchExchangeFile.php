<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Integrations\Exchange\ExchangeRunner;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * IX-06, NF-175: one source, one look (the download takes at most 25 s).
 */
class FetchExchangeFile implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public int $uniqueFor = 600;

    public function __construct(public int $sourceId) {}

    public function uniqueId(): string
    {
        return (string) $this->sourceId;
    }

    public function handle(ExchangeRunner $runner): void
    {
        $runner->check($this->sourceId);
    }
}
