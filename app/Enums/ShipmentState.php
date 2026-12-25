<?php

declare(strict_types=1);

namespace App\Enums;

/** SH-02: state of a shipment. */
enum ShipmentState: string
{
    case Draft = 'draft';
    case Requested = 'requested';
    case Registered = 'registered';
    case Failed = 'failed';
    case Unknown = 'unknown';
    case Cancelled = 'cancelled';
}
