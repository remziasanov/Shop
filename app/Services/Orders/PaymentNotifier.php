<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Jobs\SendOrderPaymentMail;
use App\Models\Order;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\OrderDeskSettings;
use Throwable;

/**
 * PS-07: tells the customer of a payment operation after commit, only for the events switched on in the settings. The
 * mail and the Telegram message are queued, the cabinet notice is written; a failure of one channel never stops the
 * others and never reaches the operation.
 */
final class PaymentNotifier
{
    public function __construct(
        private readonly OrderDeskSettings $desk,
        private readonly CustomerNotificationService $cabinet,
        private readonly CustomerTelegramNotifier $telegram,
    ) {}

    /** Whether the shop reports this event at all (the default and visibility of «Уведомить покупателя»). */
    public function isEventEnabled(string $event): bool
    {
        return $this->desk->payments_enabled && match ($event) {
            PaymentLedger::EVENT_PAID => $this->desk->payment_notify_paid,
            PaymentLedger::EVENT_PARTIAL => $this->desk->payment_notify_partial,
            PaymentLedger::EVENT_REFUND => $this->desk->payment_notify_refund,
            default => false,
        };
    }

    public function announce(Order $order, int $operationId, string $event, int $amount, PaymentSummary $summary): void
    {
        if (! $this->isEventEnabled($event)) {
            return;
        }

        $refund = $event === PaymentLedger::EVENT_REFUND;

        foreach ([
            function () use ($order, $refund, $amount, $summary): void {
                if (filled($order->customer_email)) {
                    SendOrderPaymentMail::dispatch($order->id, $refund, $amount, $summary->paid, $summary->total);
                }
            },
            fn () => $this->cabinet->notifyPayment($order, $operationId, $refund, $amount, $summary),
            fn () => $this->telegram->paymentChanged($order, $operationId, $refund, $amount, $summary),
        ] as $channel) {
            try {
                $channel();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
