<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\DeliveryCity;
use App\Models\PickupPoint;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * PP-03: the cities of `delivery_cities`, rebuilt from the pickup points in portions of 1000 cities. Portable SQL: a
 * keyset over (region, city), no window functions.
 */
final class CityDirectory
{
    public const BATCH = 1000;

    public const CACHE_SECONDS = 6 * 3600;

    private const VERSION_KEY = 'delivery:cities:version';

    /**
     * The services with points in a city, with the identifier each uses for it (empty when it has none). Cached, so that
     * a calculation answered by the cache makes no query (PP-03); a rebuild starts a new version.
     *
     * @return array<string, string> by carrier code
     */
    public function carriersOf(string $regionCode, string $cityKey): array
    {
        $key = 'delivery:city:'.Cache::get(self::VERSION_KEY, '0').':'.sha1($regionCode.'|'.$cityKey);

        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $city = DeliveryCity::query()->where('region_code', $regionCode)->where('city_key', $cityKey)->first(['carrier_codes']);
        $codes = $city->carrier_codes ?? [];

        // A city nobody has points in is not remembered: what visitors type cannot grow the file cache.
        if ($codes !== []) {
            Cache::put($key, $codes, self::CACHE_SECONDS);
        }

        return $codes;
    }

    private function forget(): void
    {
        Cache::forever(self::VERSION_KEY, Str::random(12));
    }

    /**
     * One portion after the given city.
     *
     * @return array{0: string, 1: string}|null the last city of the portion; null when there is nothing left
     */
    public function rebuild(string $afterRegion, string $afterKey): ?array
    {
        $rows = $this->active()
            ->where(fn (Builder $query) => $query->where('region_code', '>', $afterRegion)
                ->orWhere(fn (Builder $inner) => $inner->where('region_code', $afterRegion)->where('city_key', '>', $afterKey)))
            ->groupBy('region_code', 'city_key')
            ->orderBy('region_code')->orderBy('city_key')
            ->limit(self::BATCH)
            ->selectRaw('region_code, city_key, MIN(city) as name, MIN(postal_code) as postal_code, MIN(lat) as lat, MIN(lon) as lon, COUNT(*) as points')
            ->get();

        $this->forget();

        if ($rows->isEmpty()) {
            return null;
        }

        $codes = [];

        foreach ($this->active()->whereIn('city_key', $rows->pluck('city_key')->all())
            ->distinct()->get(['region_code', 'city_key', 'carrier', 'carrier_city_code']) as $row) {
            $previous = $codes[$row->region_code.'|'.$row->city_key][$row->carrier] ?? '';
            // Every service with a point is listed, with or without an identifier of the city.
            $codes[$row->region_code.'|'.$row->city_key][$row->carrier] = $previous !== '' ? $previous : (string) $row->carrier_city_code;
        }

        $now = now()->format('Y-m-d H:i:s');

        DeliveryCity::query()->upsert($rows->map(fn (object $row): array => [
            'region_code' => $row->region_code,
            'city_key' => $row->city_key,
            'name' => $row->name,
            'postal_code' => $row->postal_code,
            'lat' => $row->lat,
            'lon' => $row->lon,
            'carrier_codes' => (string) json_encode($codes[$row->region_code.'|'.$row->city_key] ?? (object) []),
            'points_count' => $row->points,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all(), ['region_code', 'city_key'], ['name', 'postal_code', 'lat', 'lon', 'carrier_codes', 'points_count', 'updated_at']);

        $last = $rows->last();

        return [(string) $last->region_code, (string) $last->city_key];
    }

    /** Cities the last rebuild did not touch have no points any more. */
    public function emptyOlder(string $since): void
    {
        DeliveryCity::query()->where('updated_at', '<', $since)->update(['points_count' => 0, 'carrier_codes' => null]);
        $this->forget();
    }

    private function active(): Builder
    {
        return PickupPoint::query()->toBase()->where('is_active', true)->where('hidden_by_staff', false)->whereNotNull('region_code');
    }
}
