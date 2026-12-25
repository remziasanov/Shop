<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** SH-05: what the service knows about a shipment; `found` false when it has none with that reference. */
final readonly class ShipmentInfo
{
    public function __construct(
        public bool $found,
        public ?string $reference = null,
        public ?string $trackingNumber = null,
        public ?int $cost = null,
    ) {}
}
