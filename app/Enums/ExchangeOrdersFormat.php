<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-08: the format of the order export.
 */
enum ExchangeOrdersFormat: string
{
    case Xlsx = 'xlsx';
    case CommerceMl = 'commerceml';
}
