<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\AuditAction;
use App\Enums\DeliveryKind;
use App\Enums\ZonePlaceType;
use App\Exceptions\DeliveryZoneException;
use App\Models\DeliveryZone;
use App\Models\DeliveryZonePlace;
use App\Models\DeliveryZoneRate;
use App\Models\User;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\MethodCodes;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of delivery zones (DZ-04, DZ-05): the rules, the limits, the rights and the journal. A save replaces
 * the places and tariffs of the zone in one transaction.
 *
 * Input: `name`, `is_active`, `is_default`, `sort_order`; `places` = list of {type, region_code, value: city name or
 * index prefix}; `rates` = list of {method_code, weight_to (kg), price (rubles), days_min, days_max, extra_per_kg}.
 */
final class ZoneSaver
{
    public const MAX_ZONES = 50;

    public const MAX_PLACES = 2000;

    public const MAX_RATES = 2000;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly DeliveryFeatures $features,
        private readonly ZoneCatalog $catalog,
        private readonly AuditLogger $audit,
        private readonly SalesSettings $sales,
    ) {}

    /**
     * Method codes a tariff can be set for: the rows of kind `zones`.
     *
     * @return array<string, string> code => name
     */
    public function zoneMethods(): array
    {
        $codes = MethodCodes::codesOf($this->sales->delivery_methods);
        $methods = [];

        foreach (array_values($this->sales->delivery_methods) as $index => $row) {
            if (CheckoutMethods::kindOf($row) === DeliveryKind::Zones) {
                $methods[$codes[$index]] = (string) ($row['name'] ?? $codes[$index]);
            }
        }

        return $methods;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DeliveryZoneException
     * @throws AuthorizationException
     */
    public function save(?DeliveryZone $zone, array $data, User $actor, bool $record = true): DeliveryZone
    {
        // A file load ($record false, journalled once by the loader) goes by `update`, new zones included (NF-127).
        $this->authorize($actor, $zone === null && $record ? 'create' : 'update');

        return DB::transaction(function () use ($zone, $data, $actor, $record): DeliveryZone {
            // Zone saves are rare: locking all zones serializes them, so limits and «one place, one zone» hold.
            $others = DeliveryZone::query()->lockForUpdate()->get()->reject(fn (DeliveryZone $other): bool => $other->id === $zone?->id);
            $name = trim((string) ($data['name'] ?? ''));

            if ($name === '' || mb_strlen($name) > 100) {
                throw new DeliveryZoneException(__('delivery_zones.errors.name'));
            }

            if ($others->contains(fn (DeliveryZone $other): bool => mb_strtolower($other->name) === mb_strtolower($name))) {
                throw new DeliveryZoneException(__('delivery_zones.errors.name_taken', ['name' => $name]));
            }

            if ($zone === null && $others->count() >= self::MAX_ZONES) {
                throw new DeliveryZoneException(__('delivery_zones.errors.too_many_zones', ['max' => self::MAX_ZONES]));
            }

            $default = (bool) ($data['is_default'] ?? false);
            $otherDefault = $others->first(fn (DeliveryZone $other): bool => $other->is_default);

            if ($default && $otherDefault !== null) {
                throw new DeliveryZoneException(__('delivery_zones.errors.default_taken', ['name' => $otherDefault->name]));
            }

            $places = $this->places((array) ($data['places'] ?? []), $zone);
            $rates = $this->rates((array) ($data['rates'] ?? []));

            $zone ??= new DeliveryZone;
            $zone->fill([
                'name' => $name,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'is_default' => $default,
                'sort_order' => max(-1_000_000, min(1_000_000, (int) ($data['sort_order'] ?? 0))),
            ])->save();

            DeliveryZonePlace::query()->where('zone_id', $zone->id)->delete();
            DeliveryZoneRate::query()->where('zone_id', $zone->id)->delete();

            foreach ($places as $place) {
                DeliveryZonePlace::query()->create($place + ['zone_id' => $zone->id]);
            }

            foreach ($rates as $rate) {
                (new DeliveryZoneRate)->forceFill($rate + ['zone_id' => $zone->id])->save();
            }

            $this->catalog->flush();

            if ($record) {
                $this->audit->record(AuditAction::DeliveryZoneSaved, $actor, $zone, ['places' => count($places), 'rates' => count($rates)]);
            }

            return $zone->unsetRelation('places')->unsetRelation('rates');
        });
    }

    /**
     * Orders keep the name of the zone; places and tariffs go with it.
     *
     * @throws AuthorizationException
     */
    public function delete(DeliveryZone $zone, User $actor): void
    {
        $this->authorize($actor, 'delete');

        DB::transaction(function () use ($zone, $actor): void {
            $counts = ['places' => $zone->places()->count(), 'rates' => $zone->rates()->count()];
            $zone->delete();
            $this->catalog->flush();
            $this->audit->record(AuditAction::DeliveryZoneDeleted, $actor, $zone, $counts);
        });
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return list<array{type: ZonePlaceType, region_code: string, value: string}>
     */
    private function places(array $input, ?DeliveryZone $zone): array
    {
        $places = [];

        foreach ($input as $row) {
            $row = (array) $row;
            $type = ZonePlaceType::tryFrom((string) ($row['type'] ?? '')) ?? throw new DeliveryZoneException(__('delivery_zones.errors.place_type'));
            $region = $type === ZonePlaceType::PostalPrefix ? '' : (string) ($row['region_code'] ?? '');

            if ($type !== ZonePlaceType::PostalPrefix && ! Regions::exists($region)) {
                throw new DeliveryZoneException(__('delivery_zones.errors.place_region'));
            }

            $value = trim((string) ($row['value'] ?? ''));

            $value = match ($type) {
                ZonePlaceType::Region => '',
                ZonePlaceType::City => mb_strlen($value) <= Destination::MAX_CITY && CityKey::of($value) !== ''
                    ? CityKey::of($value)
                    : throw new DeliveryZoneException(__('delivery_zones.errors.place_city')),
                ZonePlaceType::PostalPrefix => preg_match('/^\d{2,6}$/', $value) === 1
                    ? $value
                    : throw new DeliveryZoneException(__('delivery_zones.errors.place_prefix')),
            };

            $key = $type->value.'|'.$region.'|'.$value;

            if (isset($places[$key])) {
                throw new DeliveryZoneException(__('delivery_zones.errors.place_repeated', ['place' => self::describe($type, $region, $value)]));
            }

            $places[$key] = ['type' => $type, 'region_code' => $region, 'value' => $value];
        }

        $taken = DeliveryZonePlace::query()->with('zone')->when($zone !== null, fn ($query) => $query->where('zone_id', '!=', $zone?->id))->get();

        foreach ($taken as $other) {
            $key = $other->type->value.'|'.$other->region_code.'|'.$other->value;

            if (isset($places[$key])) {
                throw new DeliveryZoneException(__('delivery_zones.errors.place_taken', ['place' => self::describe($other->type, $other->region_code, $other->value), 'zone' => $other->zone->name]));
            }
        }

        if ($taken->count() + count($places) > self::MAX_PLACES) {
            throw new DeliveryZoneException(__('delivery_zones.errors.too_many_places', ['max' => self::MAX_PLACES]));
        }

        return array_values($places);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private function rates(array $input): array
    {
        if (count($input) > self::MAX_RATES) {
            throw new DeliveryZoneException(__('delivery_zones.errors.too_many_rates', ['max' => self::MAX_RATES]));
        }

        $methods = $this->zoneMethods();
        $rates = [];

        foreach ($input as $row) {
            $row = (array) $row;
            $method = (string) ($row['method_code'] ?? '');

            if (! isset($methods[$method])) {
                throw new DeliveryZoneException(__('delivery_zones.errors.method'));
            }

            try {
                $weight = filled($row['weight_to'] ?? null) ? Measure::gramsFromKg((string) $row['weight_to']) : null;
            } catch (InvalidArgumentException) {
                throw new DeliveryZoneException(__('delivery_zones.errors.weight'));
            }

            $price = $this->money($row['price'] ?? null) ?? throw new DeliveryZoneException(__('delivery_zones.errors.price'));
            $extra = filled($row['extra_per_kg'] ?? null) ? ($this->money($row['extra_per_kg']) ?? throw new DeliveryZoneException(__('delivery_zones.errors.price'))) : null;

            if ($extra !== null && $weight === null) {
                throw new DeliveryZoneException(__('delivery_zones.errors.extra_without_weight'));
            }

            $min = $this->days($row['days_min'] ?? null);
            $max = $this->days($row['days_max'] ?? null);

            if ($min !== null && $max !== null && $min > $max) {
                throw new DeliveryZoneException(__('delivery_zones.errors.days'));
            }

            $key = $method.'|'.($weight ?? 'any');

            if (isset($rates[$key])) {
                throw new DeliveryZoneException(__('delivery_zones.errors.rate_repeated', ['method' => $methods[$method]]));
            }

            $rates[$key] = [
                'method_code' => $method,
                'weight_to_g' => $weight,
                'price' => Money::toRubles($price),
                'days_min' => $min,
                'days_max' => $max,
                'extra_per_kg' => $extra === null ? null : Money::toRubles($extra),
            ];
        }

        return array_values($rates);
    }

    private function money(mixed $value): ?int
    {
        $value = str_replace([' ', ','], ['', '.'], trim((string) $value));

        return preg_match('/^\d{1,7}(\.\d{1,2})?$/', $value) === 1 ? Money::fromRubles($value) : null;
    }

    private function days(mixed $value): ?int
    {
        if (blank($value)) {
            return null;
        }

        return preg_match('/^\d{1,3}$/', trim((string) $value)) === 1 ? (int) $value : throw new DeliveryZoneException(__('delivery_zones.errors.days'));
    }

    public static function describe(ZonePlaceType $type, string $region, string $value): string
    {
        return match ($type) {
            ZonePlaceType::Region => (string) Regions::name($region),
            ZonePlaceType::City => $value.' ('.Regions::name($region).')',
            ZonePlaceType::PostalPrefix => __('delivery_zones.prefix', ['value' => $value]),
        };
    }

    private function authorize(User $actor, string $action): void
    {
        if (! $this->features->zones() || ! $this->permissions->allows($actor, 'delivery_zones.'.$action)) {
            throw new AuthorizationException;
        }
    }
}
