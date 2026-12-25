<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use App\Enums\CarrierService;

/** SH-03, SH-05 (part 3): what a shipment sends; only these fields leave the shop (NF-132). Money is kopecks. */
final readonly class ShipmentRequest
{
    /**
     * @param  list<array{name: string, qty: int, price: int}>  $items
     */
    public function __construct(
        public string $uuid,
        public string $orderNumber,
        public CarrierService $service,
        public ?string $tariffCode,
        public Place $origin,
        public Place $destination,
        public ?string $pickupPointCode,
        public ?string $address,
        public string $recipientName,
        public string $recipientPhone,
        public ?string $recipientEmail,
        public int $weightG,
        public int $lengthMm,
        public int $widthMm,
        public int $heightMm,
        public int $declaredValue,
        public int $codAmount,
        public array $items,
        public ?string $comment = null,
    ) {}
}
