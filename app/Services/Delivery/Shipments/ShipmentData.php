<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Services\Delivery\Destination;

/** SH-03: what the staff member chose in the form. Money is kopecks, weight grams, sides millimetres. */
final readonly class ShipmentData
{
    public function __construct(
        public CarrierCode $carrier,
        public CarrierService $service,
        public ?string $tariffCode = null,
        /** Only read for an order without delivery data; else the order's own destination is used. */
        public ?Destination $destination = null,
        /** Another pickup point than the order's; null keeps the order's. */
        public ?int $pickupPointId = null,
        public ?int $weightG = null,
        public ?int $lengthMm = null,
        public ?int $widthMm = null,
        public ?int $heightMm = null,
        public int $declaredValue = 0,
        public int $codAmount = 0,
        public ?string $comment = null,
        public bool $notifyCustomer = false,
    ) {}
}
