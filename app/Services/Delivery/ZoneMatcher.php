<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\ZonePlaceType;

/**
 * DZ-04: the zone of an address — the city of the region, else the longest postal prefix, else the region, else the
 * «Остальные адреса» zone, else none.
 *
 * @phpstan-import-type Zone from ZoneCatalog
 */
final class ZoneMatcher
{
    /** @var array<string, array<string, mixed>|null> per request */
    private array $found = [];

    public function __construct(private readonly ZoneCatalog $catalog) {}

    /**
     * @return Zone|null
     */
    public function find(Destination $destination): ?array
    {
        $key = $destination->regionCode.'|'.$destination->cityKey.'|'.$destination->postalCode;

        if (! array_key_exists($key, $this->found)) {
            $this->found[$key] = $this->search($this->catalog->zones(), $destination);
        }

        /** @var Zone|null */
        return $this->found[$key];
    }

    /**
     * @param  list<Zone>  $zones
     * @return Zone|null
     */
    private function search(array $zones, Destination $destination): ?array
    {
        $byPrefix = null;
        $length = 0;
        $byRegion = null;
        $default = null;

        foreach ($zones as $zone) {
            $default ??= $zone['is_default'] ? $zone : null;

            foreach ($zone['places'] as $place) {
                switch (ZonePlaceType::tryFrom($place['type'])) {
                    case ZonePlaceType::City:
                        if ($place['region_code'] === $destination->regionCode && $place['value'] === $destination->cityKey) {
                            return $zone;
                        }
                        break;
                    case ZonePlaceType::PostalPrefix:
                        if ($destination->postalCode !== null && strlen($place['value']) > $length && str_starts_with($destination->postalCode, $place['value'])) {
                            $byPrefix = $zone;
                            $length = strlen($place['value']);
                        }
                        break;
                    case ZonePlaceType::Region:
                        $byRegion ??= $place['region_code'] === $destination->regionCode ? $zone : null;
                        break;
                    default:
                }
            }
        }

        return $byPrefix ?? $byRegion ?? $default;
    }
}
