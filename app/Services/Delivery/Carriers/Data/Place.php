<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** A city for a service: the identifier of the service when known, else the index. No street, name or phone (NF-132). */
final readonly class Place
{
    public function __construct(
        public string $regionCode,
        public string $city,
        public ?string $postalCode = null,
        public ?string $carrierCityCode = null,
    ) {}
}
