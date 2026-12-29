<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-06: what happens to stock units that are not in the file.
 */
enum ExchangeMissingUnits: string
{
    case Keep = 'keep';
    case Zero = 'zero';
}
