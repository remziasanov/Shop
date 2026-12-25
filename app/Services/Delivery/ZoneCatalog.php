<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\DeliveryZone;
use App\Support\Money;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\DB;

/**
 * The active zones with their places and tariffs as plain arrays, cached whole (DZ-04, NF-129). Any change of a zone,
 * place or tariff starts a new version of the cache key, after the transaction commits.
 *
 * @phpstan-type ZoneRate array{method: string, weight_to_g: int|null, price: int, days_min: int|null, days_max: int|null, extra_per_kg: int|null}
 * @phpstan-type Zone array{id: int, name: string, is_default: bool, places: list<array{type: string, region_code: string, value: string}>, rates: list<ZoneRate>}
 */
final class ZoneCatalog
{
    private const VERSION_KEY = 'delivery.zones.version';

    private const KEY_PREFIX = 'delivery.zones.';

    public function __construct(private readonly CacheRepository $cache) {}

    /**
     * Active zones in their order.
     *
     * @return list<Zone>
     */
    public function zones(): array
    {
        return $this->cache->rememberForever(self::KEY_PREFIX.$this->version(), fn (): array => $this->read());
    }

    public function flush(): void
    {
        DB::afterCommit(function (): void {
            $version = $this->version();
            $this->cache->forever(self::VERSION_KEY, $version + 1);
            $this->cache->forget(self::KEY_PREFIX.$version);
        });
    }

    private function version(): int
    {
        return (int) $this->cache->get(self::VERSION_KEY, 0);
    }

    /**
     * @return list<Zone>
     */
    private function read(): array
    {
        return DeliveryZone::query()->where('is_active', true)->with(['places', 'rates'])->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (DeliveryZone $zone): array => [
                'id' => $zone->id,
                'name' => $zone->name,
                'is_default' => $zone->is_default,
                'places' => array_values($zone->places->map(fn ($place): array => ['type' => $place->type->value, 'region_code' => $place->region_code, 'value' => $place->value])->all()),
                'rates' => array_values($zone->rates->map(fn ($rate): array => [
                    'method' => $rate->method_code,
                    'weight_to_g' => $rate->weight_to_g,
                    'price' => Money::fromRubles($rate->price),
                    'days_min' => $rate->days_min,
                    'days_max' => $rate->days_max,
                    'extra_per_kg' => $rate->extra_per_kg === null ? null : Money::fromRubles($rate->extra_per_kg),
                ])->all()),
            ])->values()->all();
    }
}
