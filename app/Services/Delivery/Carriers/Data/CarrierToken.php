<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** DL-02: an access token of a service and how long it lives. */
final readonly class CarrierToken
{
    public function __construct(
        public string $value,
        public int $lifetimeSeconds,
    ) {}
}
