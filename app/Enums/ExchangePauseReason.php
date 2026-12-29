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
    /** NF-177: the address or the header cannot be decrypted (the application key changed). */
    case Unreadable = 'unreadable';
}
