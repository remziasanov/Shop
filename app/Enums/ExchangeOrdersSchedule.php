<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-09: the order export into the folder.
 */
enum ExchangeOrdersSchedule: string
{
    case Off = 'off';
    case Hourly = 'hourly';
    case Daily = 'daily';
}
