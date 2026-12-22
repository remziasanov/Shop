<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\StockSubscription;
use App\Services\Stock\BackInStockService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One claimed «back in stock» request (BS-07, NT-01): re-checks the product for the recipient and queues the letter or
 * the Telegram message. Carries only the id of the request.
 */
class SendBackInStockNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $subscriptionId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(BackInStockService $service): void
    {
        $service->deliver($this->subscriptionId);
    }

    public function failed(Throwable $e): void
    {
        StockSubscription::markUndelivered($this->subscriptionId);

        // The class only: a mail or database message may quote the address (NF-15).
        Log::warning('Back in stock notification failed', ['subscription_id' => $this->subscriptionId, 'exception' => $e::class]);
    }
}
