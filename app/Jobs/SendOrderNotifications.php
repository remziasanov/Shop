<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Models\Order;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Telegram\Staff\StaffOrderNotifier;
use App\Settings\NotificationSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fan-out of the notifications of one event (NT-01). It only decides which channels apply (settings toggles)
 * and queues one small job per channel and recipient, so one failing channel neither blocks nor repeats the others.
 */
class SendOrderNotifications implements ShouldQueue
{
    use Queueable;

    public const EVENT_CREATED = 'created';

    public const EVENT_STATUS_CHANGED = 'status_changed';

    public const EVENT_EXPIRED = 'expired';

    /** DO-11: the shop part of «created» only (a manual order; the customer is told separately). */
    public const EVENT_CREATED_SHOP = 'created_shop';

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly int $orderId,
        public readonly string $event,
        public readonly ?string $toStatus = null,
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

    public function handle(NotificationSettings $settings, TelegramNotifier $telegram): void
    {
        $order = Order::query()->find($this->orderId);

        if ($order === null) {
            return;
        }

        $jobs = match ($this->event) {
            self::EVENT_CREATED => [...$this->createdCustomer($order, $settings), ...$this->createdShop($order, $settings, $telegram)],
            self::EVENT_CREATED_SHOP => $this->createdShop($order, $settings, $telegram),
            self::EVENT_STATUS_CHANGED => $this->statusChanged($order, $settings),
            self::EVENT_EXPIRED => $this->expired($order, $settings, $telegram),
            default => [],
        };

        // All or nothing: a failure rolls the whole group back, so the retry of this job cannot send twice.
        JobFanOut::dispatch($jobs);
    }

    /**
     * @return list<ShouldQueue>
     */
    private function createdCustomer(Order $order, NotificationSettings $settings): array
    {
        $jobs = [];

        // MR-11: the two requests of one checkout get ONE letter, sent for the earlier one (it lists both).
        $sentByRelated = $order->related_order_id !== null && $order->related_order_id < $order->id;

        if ($settings->notify_customer_new && filled($order->customer_email) && ! $sentByRelated) {
            $jobs[] = new SendMailNotification($order->id, SendMailNotification::CUSTOMER_PLACED);
        }

        return $jobs;
    }

    /**
     * @return list<ShouldQueue>
     */
    private function createdShop(Order $order, NotificationSettings $settings, TelegramNotifier $telegram): array
    {
        $jobs = [];
        $typeEnabled = match ($order->type) {
            OrderType::Order => $settings->notify_event_order,
            OrderType::Reservation => $settings->notify_event_reservation,
            OrderType::Inquiry => $settings->notify_event_inquiry,
        };

        if (! $typeEnabled) {
            return $jobs;
        }

        if ($settings->notify_shop_email) {
            foreach (array_unique(array_filter($settings->notify_emails)) as $email) {
                $jobs[] = new SendMailNotification($order->id, SendMailNotification::SHOP_NEW, $email);
            }
        }

        if ($telegram->isEnabled() && $settings->notify_shop_telegram) {
            $jobs[] = new SendTelegramNotification($order->id, SendTelegramNotification::NEW_REQUEST);
        }

        // TS-08: staff who asked for personal messages (their right to see requests is checked again when sending).
        foreach (app(StaffOrderNotifier::class)->personalRecipients() as $user) {
            $jobs[] = new SendStaffPersonalNotification($order->id, $user->id);
        }

        return $jobs;
    }

    /**
     * @return list<ShouldQueue>
     */
    private function statusChanged(Order $order, NotificationSettings $settings): array
    {
        $status = $this->toStatus !== null ? OrderStatus::tryFrom($this->toStatus) : null;

        if ($status === null || ! OrderStatusChangedCustomerMail::shouldNotify($status, $order)) {
            return [];
        }

        if ($settings->notify_customer_status && filled($order->customer_email)) {
            return [new SendMailNotification($order->id, SendMailNotification::CUSTOMER_STATUS, null, $status->value)];
        }

        return [];
    }

    /**
     * @return list<ShouldQueue>
     */
    private function expired(Order $order, NotificationSettings $settings, TelegramNotifier $telegram): array
    {
        if ($telegram->isEnabled() && $settings->notify_reservation_expired) {
            return [new SendTelegramNotification($order->id, SendTelegramNotification::EXPIRED)];
        }

        return [];
    }
}
