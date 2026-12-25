<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use App\Enums\CarrierService;

/** One tariff of a service: price in kopecks, term in days. */
final readonly class CarrierQuote
{
    public function __construct(
        public CarrierService $service,
        public string $tariffCode,
        public string $tariffName,
        public int $price,
        public ?int $daysMin = null,
        public ?int $daysMax = null,
    ) {}

    /** @return array{service: string, code: string, name: string, price: int, min: int|null, max: int|null} */
    public function toArray(): array
    {
        return ['service' => $this->service->value, 'code' => $this->tariffCode, 'name' => $this->tariffName, 'price' => $this->price, 'min' => $this->daysMin, 'max' => $this->daysMax];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): ?self
    {
        $service = CarrierService::tryFrom((string) ($row['service'] ?? ''));

        return $service === null ? null : new self($service, (string) $row['code'], (string) $row['name'], (int) $row['price'], $row['min'] === null ? null : (int) $row['min'], $row['max'] === null ? null : (int) $row['max']);
    }
}
