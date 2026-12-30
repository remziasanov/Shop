<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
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
        /** DL-12: what a carrier method adds. `carrierPrice` is the price of the service before the rules. */
        public ?CarrierCode $carrier = null,
        public ?CarrierService $service = null,
        public ?string $tariffCode = null,
        public ?string $tariffName = null,
        public ?int $carrierPrice = null,
        public ?string $carrierCityCode = null,
        /** DL-09: the fallback term typed in the method row, instead of days. */
        public ?string $termText = null,
    ) {}

    public static function of(int $price, DeliveryPriceSource $source, ?int $calculated = null, ?int $daysMin = null, ?int $daysMax = null, ?int $zoneId = null, ?string $zoneName = null): self
    {
        return new self($price, $source, $calculated, $daysMin, $daysMax, $zoneId, $zoneName);
    }

    /**
     * A price of a delivery service (DL-07…DL-09).
     */
    public static function carrier(
        CarrierCode $carrier,
        CarrierService $service,
        int $price,
        DeliveryPriceSource $source,
        ?int $calculated = null,
        ?int $daysMin = null,
        ?int $daysMax = null,
        ?string $tariffCode = null,
        ?string $tariffName = null,
        ?int $carrierPrice = null,
        ?string $carrierCityCode = null,
        ?string $termText = null,
    ): self {
        return new self($price, $source, $calculated, $daysMin, $daysMax, null, null, false, null, $carrier, $service, $tariffCode, $tariffName, $carrierPrice, $carrierCityCode, $termText);
    }

    /** Kept on the server between the page and the submit (DL-11). @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'price' => $this->price, 'source' => $this->source?->value, 'calculated' => $this->calculatedPrice, 'min' => $this->daysMin, 'max' => $this->daysMax,
            'carrier' => $this->carrier?->value, 'service' => $this->service?->value, 'tariff' => $this->tariffCode, 'name' => $this->tariffName,
            'carrier_price' => $this->carrierPrice, 'city_code' => $this->carrierCityCode, 'term' => $this->termText,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): ?self
    {
        $source = DeliveryPriceSource::tryFrom((string) ($row['source'] ?? ''));
        $carrier = CarrierCode::tryFrom((string) ($row['carrier'] ?? ''));
        $service = CarrierService::tryFrom((string) ($row['service'] ?? ''));

        if ($source === null || $carrier === null || $service === null) {
            return null;
        }

        return self::carrier($carrier, $service, (int) $row['price'], $source, $row['calculated'], $row['min'], $row['max'], $row['tariff'], $row['name'], $row['carrier_price'], $row['city_code'], $row['term']);
    }

    /** DL-09: the buyer is told that the price is preliminary. */
    public function preliminary(): bool
    {
        return in_array($this->source, [DeliveryPriceSource::Fallback, DeliveryPriceSource::CarrierCached], true);
    }

    /** A carrier method nobody has asked about yet: it can be chosen, but has no price (DL-11). */
    public static function pending(CarrierCode $carrier, CarrierService $service): self
    {
        return new self(0, null, carrier: $carrier, service: $service);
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

    public function isPending(): bool
    {
        return $this->source === null && $this->carrier !== null && $this->unavailable === null;
    }

    public function isManager(): bool
    {
        return $this->source === DeliveryPriceSource::Manager;
    }

    /** DZ-07: «бесплатно от» and the free delivery code zero the price; the calculated one is kept. */
    public function free(): self
    {
        return new self(0, DeliveryPriceSource::Free, $this->calculatedPrice, $this->daysMin, $this->daysMax, $this->zoneId, $this->zoneName, false, null, $this->carrier, $this->service, $this->tariffCode, $this->tariffName, $this->carrierPrice, $this->carrierCityCode, $this->termText);
    }

    /** The term as the customer reads it; null when there is none to show. */
    public function term(): ?string
    {
        return $this->termText ?? DeliveryTerm::format($this->daysMin, $this->daysMax);
    }

    /** DL-11: false while a staff member still has to set or confirm the price. */
    public function confirmed(): bool
    {
        return ! in_array($this->source, [DeliveryPriceSource::Manager, DeliveryPriceSource::Fallback, DeliveryPriceSource::CarrierCached], true);
    }
}
