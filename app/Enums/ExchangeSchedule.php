<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-02: how often a source is checked.
 */
enum ExchangeSchedule: string
{
    case Every30Minutes = 'every_30_minutes';
    case Hourly = 'hourly';
    case Every3Hours = 'every_3_hours';
    case Every6Hours = 'every_6_hours';
    case Daily = 'daily';
}
