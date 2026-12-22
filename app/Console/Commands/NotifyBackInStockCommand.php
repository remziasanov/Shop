<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Stock\BackInStockService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * BS-06, NF-70: every 5 minutes, at most 40 seconds; what is left is taken by the next run.
 */
#[Signature('shop:notify-back-in-stock')]
#[Description('Queue the «back in stock» messages of the products that can be bought again')]
class NotifyBackInStockCommand extends Command
{
    public function handle(BackInStockService $service): int
    {
        $queued = $service->sweep(microtime(true) + BackInStockService::SWEEP_SECONDS);

        $this->line(__('back_in_stock.command.queued', ['count' => $queued]));

        return self::SUCCESS;
    }
}
