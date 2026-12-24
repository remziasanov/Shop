<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Notifications\MailDeliveryException;
use App\Services\Reviews\ReviewRequests;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RV-28: the reminder of one order; the conditions are checked again here.
 */
class SendReviewRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $orderId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ReviewRequests $requests): void
    {
        $requests->send($this->orderId);
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Review request failed', [
            'order_id' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
