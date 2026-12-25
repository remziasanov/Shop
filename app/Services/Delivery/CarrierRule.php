<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;

/** DL-06, DL-07: the carrier part of a delivery method row. Money is kopecks. */
final readonly class CarrierRule
{
    public const ROUND_TO = [1, 10, 50, 100];

    public const DEFAULT_ROUND = 10;

    public const MIN_PERCENT = -100;

    public const MAX_PERCENT = 300;

    public function __construct(
        public CarrierCode $carrier,
        public CarrierService $service,
        public ?int $fallbackPrice = null,
        public ?string $fallbackTerm = null,
        public int $markupPercent = 0,
        public int $surcharge = 0,
        public ?int $minPrice = null,
        public ?int $maxPrice = null,
        /** Rubles the price is rounded up to. */
        public int $roundTo = self::DEFAULT_ROUND,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): ?self
    {
        $carrier = CarrierCode::tryFrom((string) ($row['carrier'] ?? ''));
        $service = CarrierService::tryFrom((string) ($row['carrier_service'] ?? ''));

        if ($carrier === null || $service === null) {
            return null;
        }

        $money = fn (string $key): ?int => is_numeric($row[$key] ?? null) ? (int) $row[$key] : null;
        $round = (int) ($row['round_to'] ?? self::DEFAULT_ROUND);
        $term = trim((string) ($row['fallback_term'] ?? ''));

        return new self(
            $carrier,
            $service,
            $money('fallback_price') === null ? null : max(0, $money('fallback_price')),
            $term === '' ? null : mb_substr($term, 0, 60),
            min(self::MAX_PERCENT, max(self::MIN_PERCENT, (int) ($row['markup_percent'] ?? 0))),
            (int) ($row['surcharge'] ?? 0),
            $money('price_min'),
            $money('price_max'),
            in_array($round, self::ROUND_TO, true) ? $round : self::DEFAULT_ROUND,
        );
    }

    /**
     * DL-07: the price of the buyer from the price of the service, in this order: percent (half up), surcharge, floor,
     * ceiling, round up. Never negative.
     */
    public function apply(int $carrierPrice): int
    {
        $price = intdiv($carrierPrice * (100 + $this->markupPercent) + 50, 100) + $this->surcharge;

        if ($this->minPrice !== null) {
            $price = max($price, $this->minPrice);
        }

        if ($this->maxPrice !== null) {
            $price = min($price, $this->maxPrice);
        }

        $price = max(0, $price);
        $unit = $this->roundTo * 100;

        return intdiv($price + $unit - 1, $unit) * $unit;
    }
}
