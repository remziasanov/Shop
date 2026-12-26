<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Enums\CustomerNotificationType;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Shipment;
use App\Services\Delivery\Shipments\ShipmentText;
use App\Services\Loyalty\LoyaltyNotices;
use App\Services\Orders\PaymentSummary;
use App\Services\Orders\TrackingLink;
use App\Support\Money;

/**
 * Notifications of the customer cabinet (CA-18): created next to the e-mails, shown in the cabinet with an unread
 * counter in the header, kept 90 days. Every read and write is scoped by the customer id (CA-28).
 */
final class CustomerNotificationService
{
    /** Hours before the end of a reservation term when the customer is warned. */
    public const EXPIRING_WINDOW_HOURS = 6;

    /**
     * Creates a notification. `$dedupeKey` makes the call idempotent: a second call with the same key for the same
     * customer creates nothing and returns null. An anonymized customer gets nothing.
     */
    public function notify(
        Customer $customer,
        CustomerNotificationType $type,
        string $title,
        string $body,
        ?string $url = null,
        ?string $dedupeKey = null,
    ): ?CustomerNotification {
        if ($customer->anonymized_at !== null) {
            return null;
        }

        if ($dedupeKey !== null && CustomerNotification::query()->where('customer_id', $customer->id)->where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        $notification = new CustomerNotification([
            'customer_id' => $customer->id,
            'type' => $type->value,
            'title' => mb_substr($title, 0, 250),
            'body' => $body,
            'url' => $url,
            'dedupe_key' => $dedupeKey,
        ]);
        $notification->save();

        return $notification;
    }

    /**
     * A status of a request of the customer changed (the same events that produce a status e-mail, plus the
     * expiry of a reservation by the system).
     */
    public function notifyStatusChanged(Order $order, OrderStatus $to): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null) {
            return null;
        }

        if ($to === OrderStatus::Expired) {
            return $this->notify(
                $customer,
                CustomerNotificationType::ReservationExpired,
                __('account.notifications.expired_title', ['number' => $order->number]),
                __('account.notifications.expired_body', ['number' => $order->number]),
                route('customer.orders.show', $order->uuid, false),
                'expired:'.$order->id,
            );
        }

        $body = __('account.notifications.status_body', ['status' => $to->label($order->type)]);

        // LP-09.
        if ($to === OrderStatus::Completed && $order->points_accrued > 0) {
            $body .= ' '.app(LoyaltyNotices::class)->accruedLine($order).'.';
        }
        $tracking = $to === OrderStatus::Shipped ? $this->trackingText($order) : null;

        return $this->notify(
            $customer,
            CustomerNotificationType::OrderStatus,
            __('account.notifications.status_title', ['type' => $order->type->label(), 'number' => $order->number]),
            $tracking === null ? $body : $body.' '.$tracking,
            route('customer.orders.show', $order->uuid, false),
        );
    }

    /**
     * DO-11: the shop placed an order for the customer (a manual order).
     */
    public function notifyOrderPlaced(Order $order): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null) {
            return null;
        }

        return $this->notify(
            $customer,
            CustomerNotificationType::OrderCreated,
            __('account.notifications.created_title', ['number' => $order->number]),
            __('account.notifications.created_body', ['total' => $order->total === null ? '—' : Money::format(Money::fromRubles($order->total))]),
            route('customer.orders.show', $order->uuid, false),
            'created:'.$order->id,
        );
    }

    /**
     * PS-07: a payment or a refund, one notice per operation.
     */
    public function notifyPayment(Order $order, int $operationId, bool $refund, int $amount, PaymentSummary $summary): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null) {
            return null;
        }

        return $this->notify(
            $customer,
            CustomerNotificationType::OrderPayment,
            __($refund ? 'payments.cabinet.refund_title' : 'payments.cabinet.paid_title', ['number' => $order->number]),
            __($refund ? 'payments.cabinet.refund_body' : 'payments.cabinet.paid_body', [
                'amount' => Money::format($amount),
                'paid' => Money::format($summary->paid),
                'total' => Money::format($summary->total),
            ]),
            route('customer.orders.show', $order->uuid, false),
            'payment:'.$operationId,
        );
    }

    /**
     * RT-19: a posted return, one notice per return; the reason is not shown.
     */
    public function notifyReturn(Order $order, OrderReturn $return): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null) {
            return null;
        }

        return $this->notify(
            $customer,
            CustomerNotificationType::OrderReturn,
            __('returns.cabinet.notification_title', ['number' => $order->number]),
            __('returns.cabinet.notification_body', ['return' => $return->number, 'amount' => Money::format(Money::fromRubles($return->refund_amount))]),
            route('customer.orders.show', $order->uuid, false),
            'return:'.$return->id,
        );
    }

    /**
     * TR-06: a number entered or changed after shipping, one notice per number.
     */
    public function notifyTracking(Order $order): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);
        $text = $this->trackingText($order);

        if ($customer === null || $text === null) {
            return null;
        }

        return $this->notify(
            $customer,
            CustomerNotificationType::OrderTracking,
            __('order_desk.tracking.cabinet.title', ['number' => $order->number]),
            $text,
            route('customer.orders.show', $order->uuid, false),
            'tracking:'.$order->id.':'.substr(hash('sha256', (string) $order->tracking_number), 0, 16),
        );
    }

    /** TK-10: the parcel waits at the point, or went with a courier; one notice per shipment. */
    public function notifyShipment(Order $order, Shipment $shipment, bool $arrived): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null) {
            return null;
        }

        return $this->notify(
            $customer,
            $arrived ? CustomerNotificationType::ShipmentArrived : CustomerNotificationType::ShipmentCourier,
            __($arrived ? 'shipments.notify.arrived_title' : 'shipments.notify.courier_title', ['number' => $order->number]),
            implode(' ', app(ShipmentText::class)->lines($order, $shipment, $arrived)),
            route('customer.orders.show', $order->uuid, false),
            'shipment:'.$shipment->id.':'.($arrived ? 'arrived' : 'courier'),
        );
    }

    private function trackingText(Order $order): ?string
    {
        $tracking = app(TrackingLink::class)->block($order);

        if ($tracking === null) {
            return null;
        }

        $text = __('order_desk.tracking.cabinet.body', ['carrier' => $tracking['carrier'] ?? '—', 'number' => $tracking['number']]);

        return $tracking['url'] === null ? $text : $text.' '.__('order_desk.tracking.cabinet.link', ['url' => $tracking['url']]);
    }

    /**
     * OE-09: the positions of a request were changed in the admin. One notification per saved edit (`$batchUuid`).
     */
    public function notifyOrderChanged(Order $order, string $batchUuid): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null) {
            return null;
        }

        $order->loadMissing('items');

        return $this->notify(
            $customer,
            CustomerNotificationType::OrderChanged,
            __('order_edit.cabinet.title', ['type' => $order->type->label(), 'number' => $order->number]),
            __('order_edit.cabinet.body', ['count' => $order->items->count(), 'total' => $order->total === null ? '—' : Money::format(Money::fromRubles($order->total))]),
            route('customer.orders.show', $order->uuid, false),
            'changed:'.$order->id.':'.$batchUuid,
        );
    }

    /**
     * «Резерв истекает»: one notification per reservation and term (a prolonged term warns again).
     */
    public function notifyReservationExpiring(Order $order): ?CustomerNotification
    {
        $customer = $this->ownerOf($order);

        if ($customer === null || $order->reserved_until === null) {
            return null;
        }

        return $this->notify(
            $customer,
            CustomerNotificationType::ReservationExpiring,
            __('account.notifications.expiring_title', ['number' => $order->number]),
            __('account.notifications.expiring_body', ['number' => $order->number, 'date' => $order->reserved_until->format('d.m.Y H:i')]),
            route('customer.orders.show', $order->uuid, false),
            'expiring:'.$order->id.':'.$order->reserved_until->getTimestamp(),
        );
    }

    /**
     * Warns the owners of active reservations that expire within the window. Safe to repeat. Stops at `$deadline`
     * (`microtime(true)`); the next run continues.
     */
    public function notifyExpiringReservations(?float $deadline = null): int
    {
        $created = 0;
        $lastId = 0;

        do {
            $orders = Order::query()
                ->expiringWithin(self::EXPIRING_WINDOW_HOURS)
                ->whereNotNull('orders.customer_id')
                ->where('orders.id', '>', $lastId)
                ->orderBy('orders.id')
                ->limit(100)
                ->get();

            foreach ($orders as $order) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return $created;
                }

                $lastId = $order->id;

                if ($this->notifyReservationExpiring($order) !== null) {
                    $created++;
                }
            }
        } while ($orders->count() === 100);

        return $created;
    }

    public function unreadCount(Customer $customer): int
    {
        return CustomerNotification::query()->where('customer_id', $customer->id)->unread()->count();
    }

    /**
     * Marks one notification of the customer as read; false when it is not theirs or does not exist.
     */
    public function markRead(Customer $customer, int $notificationId): bool
    {
        $notification = CustomerNotification::query()
            ->where('customer_id', $customer->id)
            ->whereKey($notificationId)
            ->first();

        if ($notification === null) {
            return false;
        }

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return true;
    }

    public function markAllRead(Customer $customer): int
    {
        return CustomerNotification::query()->where('customer_id', $customer->id)->unread()->update(['read_at' => now()]);
    }

    /**
     * Deletes notifications older than the retention period (CA-18, called by `shop:cleanup`); in chunks.
     */
    public function purgeOlderThan(int $days = CustomerNotification::RETENTION_DAYS, ?float $deadline = null): int
    {
        $threshold = now()->subDays($days);
        $deleted = 0;

        do {
            $ids = CustomerNotification::query()->where('created_at', '<', $threshold)->orderBy('id')->limit(1000)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += CustomerNotification::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === 1000 && ($deadline === null || microtime(true) < $deadline));

        return $deleted;
    }

    private function ownerOf(Order $order): ?Customer
    {
        if ($order->customer_id === null) {
            return null;
        }

        $customer = Customer::query()->find($order->customer_id);

        return $customer !== null && $customer->anonymized_at === null ? $customer : null;
    }
}
