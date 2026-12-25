<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\DeliveryFailureKind;
use RuntimeException;

/** DL-03: the service is not available (network, time-out, 5xx, authorisation, limit, unreadable answer). The message is scrubbed. */
class CarrierFailure extends RuntimeException
{
    public function __construct(
        public readonly DeliveryFailureKind $kind,
        string $message = '',
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }
}
