<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-14: outcome of a request. */
enum DeliveryRequestOutcome: string
{
    case Ok = 'ok';
    case Refusal = 'refusal';
    case Failure = 'failure';
    case Limited = 'limited';
    case Breaker = 'breaker';
}
