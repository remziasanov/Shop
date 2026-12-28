<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * WH-02: the kind of a failed attempt (never the text of the answer).
 */
enum WebhookFailure: string
{
    case HttpStatus = 'http_status';
    case Redirect = 'redirect';
    case Timeout = 'timeout';
    case Connection = 'connection';
    case Address = 'address';
    case Gone = 'gone';
    case RateLimited = 'rate_limited';
}
