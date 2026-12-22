<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\OrderItemsChangedCustomerMail;
use App\Models\Order;
use App\Services\Notifications\MailDeliveryException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Состав заказа изменён» to the customer (OE-09), queued after the edit commits. A failure is retried on its own and
 * never touches the saved edit.
 */
class SendOrderChangedMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /**
     * @param  int  $oldTotal  kopecks before the edit
     * @param  int  $newTotal  kopecks after the edit
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $oldTotal,
        public readonly int $newTotal,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $order = Order::query()->find($this->orderId);

        if ($order === null || blank($order->customer_email)) {
            return;
        }

        Mail::to((string) $order->customer_email)->send(new OrderItemsChangedCustomerMail($order, $this->oldTotal, $this->newTotal));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Order changed email failed', [
            'order_id' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
