<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/**
 * Where an order goes (DZ-03): a region of the built-in list, a city and an optional postal index. Built only from
 * checked input ({@see make()}).
 */
final readonly class Destination
{
    public const MAX_CITY = 100;

    private function __construct(
        public string $regionCode,
        public string $city,
        public string $cityKey,
        public ?string $postalCode,
    ) {}

    /**
     * @return self|null null while the region or the city is missing or unknown; a wrong index is dropped
     */
    public static function make(mixed $regionCode, mixed $city, mixed $postalCode = null): ?self
    {
        $regionCode = is_string($regionCode) || is_int($regionCode) ? str_pad((string) $regionCode, 2, '0', STR_PAD_LEFT) : '';
        $city = is_string($city) ? trim((string) preg_replace('/[\p{C}<>]+|\s+/u', ' ', $city)) : '';

        if (! Regions::exists($regionCode) || $city === '' || mb_strlen($city) > self::MAX_CITY) {
            return null;
        }

        $key = CityKey::of($city);
        $postalCode = is_string($postalCode) ? trim($postalCode) : '';

        return $key === '' ? null : new self($regionCode, $city, $key, preg_match('/^\d{6}$/', $postalCode) === 1 ? $postalCode : null);
    }
}
