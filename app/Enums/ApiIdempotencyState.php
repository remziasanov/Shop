<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * API-10: a stored idempotency key.
 */
enum ApiIdempotencyState: string
{
    case Processing = 'processing';
    case Done = 'done';
}
