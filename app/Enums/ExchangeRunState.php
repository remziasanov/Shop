<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-10: the outcome of one exchange run.
 */
enum ExchangeRunState: string
{
    case Unchanged = 'unchanged';
    case Fetched = 'fetched';
    case Halted = 'halted';
    case Done = 'done';
    case Failed = 'failed';
}
