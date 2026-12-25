<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why advertising mail is paused (ML-07); stored in the settings as a string.
 */
enum MarketingPauseReason: string
{
    /** Several mail server errors in a row. */
    case Errors = 'errors';

    /** The server answered «too many». */
    case Limit = 'limit';
}
