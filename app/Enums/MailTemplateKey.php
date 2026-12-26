<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The mails whose texts the editor changes (ET-02). Code and security mails, mails to the shop and the test letter have
 * no case here on purpose (D-301).
 */
enum MailTemplateKey: string
{
    case OrderPlaced = 'order_placed';
    case ReservationPlaced = 'reservation_placed';
    case InquiryPlaced = 'inquiry_placed';
    case StatusConfirmed = 'status_confirmed';
    case StatusReserved = 'status_reserved';
    case StatusReady = 'status_ready';
    case StatusShipped = 'status_shipped';
    case StatusCompleted = 'status_completed';
    case StatusCancelled = 'status_cancelled';
    case ItemsChanged = 'items_changed';
    case PaymentReceived = 'payment_received';
    case PaymentRefunded = 'payment_refunded';
    case Tracking = 'tracking';
    /** TK-10. */
    case ShipmentArrived = 'shipment_arrived';
    case ShipmentCourier = 'shipment_courier';
    case OrderReturn = 'order_return';
    case BackInStock = 'back_in_stock';
    case ReviewRequest = 'review_request';
    case WholesaleApproved = 'wholesale_approved';
    case WholesaleRejected = 'wholesale_rejected';
    case ExportReady = 'export_ready';
    case AbandonedCart = 'abandoned_cart';
    case ChainWelcome = 'chain_welcome';
    case ChainWinback = 'chain_winback';
    case ChainRepeat = 'chain_repeat';
    /** GC-31. */
    case GiftCertificate = 'gift_certificate';
    /** GC-25. */
    case CertificateExpiring = 'certificate_expiring';
    /** LP-26: a service message about the points account. */
    case PointsExpiring = 'points_expiring';

    /** Texts of advertising messages: edited on their settings tabs, independent of the editor switch (ET-01). */
    public function isAdvertising(): bool
    {
        return in_array($this, [self::AbandonedCart, self::ChainWelcome, self::ChainWinback, self::ChainRepeat], true);
    }

    public function isStatus(): bool
    {
        return str_starts_with($this->value, 'status_');
    }

    public static function forStatus(OrderStatus $status): ?self
    {
        return self::tryFrom('status_'.$status->value);
    }

    public static function forPlaced(OrderType $type): self
    {
        return match ($type) {
            OrderType::Order => self::OrderPlaced,
            OrderType::Reservation => self::ReservationPlaced,
            OrderType::Inquiry => self::InquiryPlaced,
        };
    }

    /** GC-31, GC-25: listed only while certificates exist. */
    public function isCertificate(): bool
    {
        return $this === self::GiftCertificate || $this === self::CertificateExpiring;
    }

    public static function forKind(MarketingMessageKind $kind): ?self
    {
        return self::tryFrom($kind->value);
    }

    /** ET-07: the group in the list. */
    public function group(): string
    {
        return match (true) {
            $this->isAdvertising() => 'advertising',
            $this === self::OrderPlaced, $this === self::ReservationPlaced, $this === self::InquiryPlaced,
            $this->isStatus(), $this === self::ItemsChanged => 'orders',
            $this === self::PaymentReceived, $this === self::PaymentRefunded, $this === self::Tracking, $this === self::ShipmentArrived, $this === self::ShipmentCourier, $this === self::OrderReturn => 'payment',
            default => 'customer',
        };
    }

    public function label(): string
    {
        return __('mail_templates.keys.'.$this->value);
    }
}
