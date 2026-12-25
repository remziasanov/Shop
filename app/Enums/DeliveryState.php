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
}
