<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kind of an outgoing Telegram message (TN-07, TS-03): what event it reports.
 */
enum TelegramMessageKind: string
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
    case ShipmentArrived = 'shipment_arrived';
    case ShipmentCourier = 'shipment_courier';
    case ReviewStatus = 'review_status';
    case ReviewReply = 'review_reply';
    case ReviewRequest = 'review_request';
    case OrderReturned = 'order_returned';
    case Loyalty = 'loyalty';
    /** TN-07 (v3.3): an advertising message of TZ section 41, no order. */
    case Marketing = 'marketing';
    case StaffNewOrder = 'staff_new_order';
    case StaffOrderAction = 'staff_order_action';

    public function label(): string
    {
        return __('telegram.message_kind.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
