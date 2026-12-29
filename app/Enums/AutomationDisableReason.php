<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AR-06: why a rule was switched off by the system.
 */
enum AutomationDisableReason: string
{
    case Failures = 'failures';
}
