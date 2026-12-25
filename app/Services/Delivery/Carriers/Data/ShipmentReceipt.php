<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** SH-05: the service took the request; `trackingNumber` null while the registration is still running. */
final readonly class ShipmentReceipt
{
    public function __construct(
        public string $reference,
        public ?string $trackingNumber = null,
        public ?int $cost = null,
    ) {}
}
