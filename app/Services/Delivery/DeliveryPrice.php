<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\DeliveryPriceSource;
use App\Enums\DeliveryUnavailable;

/**
 * The price of one delivery method for one order (DZ-02). Money is integer kopecks.
 *
 * `source` null: there is no price — the address is still missing (`needsDestination`) or the method is not available
 * (`unavailable`).
 */
final readonly class DeliveryPrice
{
    private function __construct(
        public int $price,
        public ?DeliveryPriceSource $source,
        public ?int $calculatedPrice = null,
        public ?int $daysMin = null,
        public ?int $daysMax = null,
        public ?int $zoneId = null,
        public ?string $zoneName = null,
        public bool $needsDestination = false,
        public ?DeliveryUnavailable $unavailable = null,
    ) {}

    public static function of(int $price, DeliveryPriceSource $source, ?int $calculated = null, ?int $daysMin = null, ?int $daysMax = null, ?int $zoneId = null, ?string $zoneName = null): self
    {
        return new self($price, $source, $calculated, $daysMin, $daysMax, $zoneId, $zoneName);
    }

    public static function needsDestination(): self
    {
        return new self(0, null, needsDestination: true);
    }

    public static function unavailable(DeliveryUnavailable $reason): self
    {
        return new self(0, null, unavailable: $reason);
    }

    /** The method can be chosen for this order. */
    public function available(): bool
    {
        return $this->unavailable === null;
    }

    public function known(): bool
    {
        return $this->source !== null;
    }

    public function isManager(): bool
    {
        return $this->source === DeliveryPriceSource::Manager;
    }

    /** DZ-07: «бесплатно от» and the free delivery code zero the price; the calculated one is kept. */
    public function free(): self
    {
        return new self(0, DeliveryPriceSource::Free, $this->calculatedPrice, $this->daysMin, $this->daysMax, $this->zoneId, $this->zoneName);
    }

    /** DL-11: false while a staff member still has to set or confirm the price. */
    public function confirmed(): bool
    {
        return ! in_array($this->source, [DeliveryPriceSource::Manager, DeliveryPriceSource::Fallback, DeliveryPriceSource::CarrierCached], true);
    }
}
