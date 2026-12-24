<?php

declare(strict_types=1);

namespace App\Services\Orders;

/**
 * The delivery service, the tracking number and the typed-in address as a form gives them (TR-05). All empty means
 * «erase». Checked by {@see ShippingCarriers::columns()}.
 */
final readonly class TrackingData
{
    public function __construct(
        public ?string $carrier = null,
        public ?string $number = null,
        public ?string $url = null,
    ) {}

    public function isEmpty(): bool
    {
        return trim((string) $this->carrier) === '' && trim((string) $this->number) === '' && trim((string) $this->url) === '';
    }
}
