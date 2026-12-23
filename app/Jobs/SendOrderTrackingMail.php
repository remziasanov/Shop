<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\OrderTrackingCustomerMail;
use App\Models\Order;
use App\Services\Notifications\MailDeliveryException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Трек-номер отправления» to the customer (TR-06). A number that was changed again or erased while the job waited is
 * not mailed; the payload holds a hash, not the number.
 */
class SendOrderTrackingMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public readonly string $numberHash;

    public function __construct(public readonly int $orderId, string $number)
    {
        $this->numberHash = hash('sha256', $number);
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

        if ($order === null || blank($order->customer_email) || blank($order->tracking_number)
            || hash('sha256', (string) $order->tracking_number) !== $this->numberHash) {
            return;
        }

        Mail::to((string) $order->customer_email)->send(new OrderTrackingCustomerMail($order));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Order tracking email failed', [
            'order_id' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
