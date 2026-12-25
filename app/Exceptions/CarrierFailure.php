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
        /** SH-05: false when no request of the operation left the shop (limit, pause, token, host). */
        public readonly bool $sent = true,
    ) {
        parent::__construct($message);
    }
}
