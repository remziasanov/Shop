<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Delivery\DeliveryFeatures;
use App\Settings\DeliverySettings;
use App\Settings\LoyaltySettings;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use App\Settings\WarehouseSettings;

/**
 * The events the shop reports to a customer in Telegram (TN-02). The values equal the customer kinds of
 * {@see TelegramMessageKind}; they are also the keys of `customers.telegram_notify_events` (the switched-off list, TN-05).
 */
enum CustomerTelegramEvent: string
{
    case OrderCreated = 'order_created';
    case StatusChanged = 'status_changed';
    case ReservationExpiring = 'reservation_expiring';
    case ReservationExpired = 'reservation_expired';
    case ItemsChanged = 'items_changed';
    case WholesaleDecision = 'wholesale_decision';
    case ExportReady = 'export_ready';
    case BackInStock = 'back_in_stock';
    case PaymentChanged = 'payment_changed';
    case TrackingUpdated = 'tracking_updated';
    /** TK-10. */
    case ShipmentArrived = 'shipment_arrived';
    case ShipmentCourier = 'shipment_courier';
    case ReviewStatus = 'review_status';
    case ReviewReply = 'review_reply';
    case ReviewRequest = 'review_request';
    /** RT-19. */
    case OrderReturned = 'order_returned';
    /** LP-26. */
    case Loyalty = 'loyalty';

    /** PS-07, TR-06, RV-25, RV-26: the events of a switched-off feature do not exist (NF-81, NF-89). */
    public function featureEnabled(): bool
    {
        return match ($this) {
            self::PaymentChanged => app(OrderDeskSettings::class)->payments_enabled,
            self::TrackingUpdated => app(OrderDeskSettings::class)->tracking_enabled,
            self::ShipmentArrived => app(DeliveryFeatures::class)->tracking() && app(DeliverySettings::class)->notify_shipment_arrived,
            self::ShipmentCourier => app(DeliveryFeatures::class)->tracking() && app(DeliverySettings::class)->notify_shipment_courier,
            self::ReviewStatus, self::ReviewReply => app(ReviewSettings::class)->enabled,
            self::ReviewRequest => app(ReviewSettings::class)->enabled && app(ReviewSettings::class)->requests_enabled,
            self::OrderReturned => app(WarehouseSettings::class)->returns_enabled && app(WarehouseSettings::class)->returns_notify_customer,
            self::Loyalty => app(LoyaltySettings::class)->points_enabled && app(LoyaltySettings::class)->points_expiry_reminder,
            default => true,
        };
    }

    /** Name of the boolean property of `TelegramSettings` that switches the event on in the shop. */
    public function settingName(): string
    {
        return 'notify_'.$this->value;
    }

    public function kind(): TelegramMessageKind
    {
        return TelegramMessageKind::from($this->value);
    }

    /** Shop-side label (settings page). */
    public function label(): string
    {
        return __('telegram_notify.events.'.$this->value);
    }

    /** Label for the customer (cabinet toggles). */
    public function customerLabel(): string
    {
        return __('telegram_notify.cabinet.events.'.$this->value);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Message kinds written to the customer (TN-07 block of the order card).
     *
     * @return list<TelegramMessageKind>
     */
    public static function kinds(): array
    {
        return array_map(fn (self $case): TelegramMessageKind => $case->kind(), self::cases());
    }
}
