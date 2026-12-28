<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Integrations\Webhooks\StockWebhooks;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * WH-10: turns the marks of changed stock units into messages, 200 units a step. Unique while waiting, so one job a
 * minute collects everything.
 */
class CollectStockWebhooks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 20;

    public int $uniqueFor = 600;

    public function handle(StockWebhooks $webhooks): void
    {
        $started = microtime(true);

        do {
            $more = $webhooks->collectBatch();
        } while ($more && microtime(true) - $started < StockWebhooks::BUDGET_SECONDS);

        if ($more) {
            self::dispatch();
        }
    }
}
