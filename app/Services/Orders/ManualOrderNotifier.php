<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Jobs\SendMailNotification;
use App\Jobs\SendOrderNotifications;
use App\Models\Order;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\NotificationSettings;
use App\Settings\OrderDeskSettings;
use Throwable;

/**
 * DO-11: who hears about a manual order. `OrderCreated` is not dispatched (D-239): the customer is told only when the
 * staff member left «Уведомить покупателя» ticked, the shop only when the setting asks for it. Everything goes through
 * queued jobs; a failure never reaches the code that created the order (NT-01).
 */
final class ManualOrderNotifier
{
    public function __construct(
        private readonly NotificationSettings $notifications,
        private readonly OrderDeskSettings $desk,
        private readonly CustomerTelegramNotifier $telegram,
        private readonly CustomerNotificationService $cabinet,
    ) {}

    public function announce(Order $order, bool $notifyCustomer): void
    {
        if ($notifyCustomer) {
            if ($this->notifications->notify_customer_new && filled($order->customer_email)) {
                $this->safely(fn () => SendMailNotification::dispatch($order->id, SendMailNotification::CUSTOMER_PLACED));
            }

            $this->safely(fn () => $this->telegram->orderCreated($order));
            $this->safely(fn () => $this->cabinet->notifyOrderPlaced($order));
        }

        if ($this->desk->manual_notify_shop) {
            $this->safely(fn () => SendOrderNotifications::dispatch($order->id, SendOrderNotifications::EVENT_CREATED_SHOP));
        }
    }

    private function safely(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
