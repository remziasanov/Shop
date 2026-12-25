<?php

declare(strict_types=1);

namespace App\Enums;

/** TK-03: unified delivery state; the order of the cases matters. */
enum DeliveryState: string
{
    case Created = 'created';
    case Accepted = 'accepted';
    case InTransit = 'in_transit';
    case Arrived = 'arrived';
    case Courier = 'courier';
    case Delivered = 'delivered';
    case NotDelivered = 'not_delivered';
    case Returning = 'returning';
    case Returned = 'returned';
    case Lost = 'lost';
    case Unknown = 'unknown';

    /** TK-03: how far along the normal way; null for the states outside of it. */
    public function step(): ?int
    {
        return match ($this) {
            self::Created => 0,
            self::Accepted => 1,
            self::InTransit => 2,
            self::Arrived, self::Courier => 3,
            self::Delivered => 4,
            default => null,
        };
    }

    public function label(): string
    {
        return __('shipments.delivery_states.'.$this->value);
    }
}
