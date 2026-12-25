<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Marketing\MarketingSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One advertising message (ML-06). One queue try: repeats are managed by `shop:mailings`.
 */
class SendMarketingMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly int $messageId) {}

    public function handle(MarketingSender $sender): void
    {
        $sender->send($this->messageId);
    }

    public function failed(Throwable $e): void
    {
        app(MarketingSender::class)->interrupted($this->messageId);
    }
}
