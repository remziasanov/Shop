<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Jobs\SendOrderTrackingMail;
use App\Models\Order;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Telegram\CustomerTelegramNotifier;
use Throwable;

/**
 * TR-06: the «Трек-номер отправления» notice for a number entered or changed after the order was shipped, after commit
 * and only when the staff member left «Уведомить покупателя» ticked.
 */
final class TrackingNotifier
{
    public function __construct(
        private readonly CustomerNotificationService $cabinet,
        private readonly CustomerTelegramNotifier $telegram,
    ) {}

    public function announce(Order $order): void
    {
        foreach ([
            function () use ($order): void {
                if (filled($order->customer_email)) {
                    SendOrderTrackingMail::dispatch($order->id, (string) $order->tracking_number);
                }
            },
            fn () => $this->cabinet->notifyTracking($order),
            fn () => $this->telegram->trackingUpdated($order),
        ] as $channel) {
            try {
                $channel();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
