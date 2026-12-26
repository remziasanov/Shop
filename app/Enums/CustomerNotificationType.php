<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kind of a cabinet notification (CA-18). Stored as a string in `customer_notifications.type`. Wholesale decisions
 * (CG-22) and finished exports (section 18) are written by the features that own them.
 */
enum CustomerNotificationType: string
{
    case OrderStatus = 'order_status';
    /** DO-11: an order entered by the shop for the customer. */
    case OrderCreated = 'order_created';
    case ReservationExpiring = 'reservation_expiring';
    case ReservationExpired = 'reservation_expired';
    case WholesaleDecision = 'wholesale_decision';
    case ExportReady = 'export_ready';
    case OrderChanged = 'order_changed';
    /** PS-07: a payment or a refund was marked. */
    case OrderPayment = 'order_payment';
    /** TR-06: a tracking number was entered after shipping. */
    case OrderTracking = 'order_tracking';
    /** RV-25: a review was published, rejected or hidden, or the shop answered it. */
    case ReviewPublished = 'review_published';
    case ReviewRejected = 'review_rejected';
    case ReviewReply = 'review_reply';
    /** RT-19: a return was posted. */
    case OrderReturn = 'order_return';
    /** TK-10. */
    case ShipmentArrived = 'shipment_arrived';
    case ShipmentCourier = 'shipment_courier';
    case TelegramLinked = 'telegram_linked';
    /** TM-04: the Telegram of the customer was linked to another account or disconnected. */
    case TelegramUnlinked = 'telegram_unlinked';
    /** LP-09, LP-17, LP-25, LP-30: a change of the points account. */
    case LoyaltyPoints = 'loyalty_points';

    public function label(): string
    {
        return __('account.notifications.types.'.$this->value);
    }
}
