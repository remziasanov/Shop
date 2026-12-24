<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\OrderPaymentCustomerMail;
use App\Models\Order;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Оплата заказа» to the customer (PS-07), queued after the operation commits. Amounts are kopecks of that moment; the
 * switches are read again when the job runs.
 */
class SendOrderPaymentMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly int $orderId,
        public readonly bool $refund,
        public readonly int $amount,
        public readonly int $paid,
        public readonly int $total,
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

    public function handle(PaymentNotifier $notifier): void
    {
        $event = match (true) {
            $this->refund => PaymentLedger::EVENT_REFUND,
            $this->paid >= $this->total => PaymentLedger::EVENT_PAID,
            default => PaymentLedger::EVENT_PARTIAL,
        };

        if (! $notifier->isEventEnabled($event)) {
            return;
        }

        $order = Order::query()->find($this->orderId);

        if ($order === null || blank($order->customer_email)) {
            return;
        }

        Mail::to((string) $order->customer_email)->send(new OrderPaymentCustomerMail($order, $this->refund, $this->amount, $this->paid, $this->total));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Order payment email failed', [
            'order_id' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
