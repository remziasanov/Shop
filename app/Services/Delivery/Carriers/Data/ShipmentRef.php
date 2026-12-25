<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use DateTimeImmutable;

/** How a shipment is named to a service: its own reference, its number, or our uuid and order number. */
final readonly class ShipmentRef
{
    public function __construct(
        public string $uuid,
        public ?string $reference = null,
        public ?string $trackingNumber = null,
        public ?string $orderNumber = null,
        public ?DateTimeImmutable $createdAt = null,
    ) {}
}
