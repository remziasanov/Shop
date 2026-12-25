<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

/** DL-02: what a driver can do. */
final readonly class CarrierCapabilities
{
    public function __construct(
        public bool $quote = false,
        public bool $pickupPoints = false,
        public bool $shipments = false,
        public bool $label = false,
        public bool $cancel = false,
        public bool $tracking = false,
        public bool $cashOnDelivery = false,
    ) {}
}
