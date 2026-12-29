<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-09: why a source is paused.
 */
enum ExchangePauseReason: string
{
    case Manual = 'manual';
    case Failures = 'failures';
}
