<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * WH-08: why a webhook address was switched off by the system.
 */
enum WebhookDisableReason: string
{
    case Failures = 'failures';
    case Gone = 'gone';
    case SecretUnreadable = 'secret_unreadable';
}
