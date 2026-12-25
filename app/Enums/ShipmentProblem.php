<?php

declare(strict_types=1);

namespace App\Enums;

/** TK-10: a problem of a shipment that needs a staff member. */
enum ShipmentProblem: string
{
    case NotDelivered = 'not_delivered';
    case Returning = 'returning';
    case Returned = 'returned';
    case Lost = 'lost';
    case StorageEnding = 'storage_ending';
    case Stale = 'stale';
    case Unreachable = 'unreachable';
    case CancelFailed = 'cancel_failed';

    public function label(): string
    {
        return __('shipments.problems.'.$this->value);
    }
}
