<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AR-07: the outcome of one run of a rule.
 */
enum AutomationRunResult: string
{
    case Done = 'done';
    case Partial = 'partial';
    case Skipped = 'skipped';
    case Failed = 'failed';
}
