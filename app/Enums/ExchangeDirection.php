<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-10: an import or an export run.
 */
enum ExchangeDirection: string
{
    case In = 'in';
    case Out = 'out';
}
