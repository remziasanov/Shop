<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-02: the format of an exchange file.
 */
enum ExchangeFormat: string
{
    case Xlsx = 'xlsx';
    case Csv = 'csv';
    case CommerceMl = 'commerceml';
}
