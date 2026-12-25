<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use App\Enums\PickupPointType;

/**
 * One pickup point as a driver read it. The texts are untrusted: the synchronisation strips markup and cuts them
 * (PP-02). `regionCode` is a code of `config/regions.php` or null when it cannot be told.
 */
final readonly class PointData
{
    public function __construct(
        public string $code,
        public PickupPointType $type,
        public string $name,
        public ?string $regionCode,
        public string $city,
        public string $address,
        public ?string $carrierCityCode = null,
        public ?string $postalCode = null,
        public ?string $lat = null,
        public ?string $lon = null,
        public ?string $workTime = null,
        public ?string $phone = null,
        public ?string $note = null,
        public ?int $maxWeightG = null,
        public ?int $maxSideMm = null,
        public ?bool $cash = null,
        public ?bool $card = null,
    ) {}
}
