<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Models\PickupPoint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * PP-07, PP-09: the pickup points a buyer may see and take, always from the shop copy. «May take» means: active, not
 * hidden, of this service, in this city, and fitting the parcel.
 */
final class PickupPointSearch
{
    public const PAGE = 20;

    /** Ten portions; further points are found by the search. */
    public const MAX_LIMIT = 200;

    public const MAP_LIMIT = 500;

    private const COLUMNS = ['id', 'carrier', 'code', 'type', 'name', 'region_code', 'city', 'city_key', 'address', 'work_time', 'phone', 'note', 'lat', 'lon', 'max_weight_g', 'max_side_mm', 'cash', 'card', 'carrier_city_code', 'postal_code'];

    public function __construct(private readonly CityDirectory $cities) {}

    /** The comparable form of a search text and of the stored `address_key` (PP-02). */
    public static function normalize(string $text): string
    {
        $text = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));

        return trim(mb_substr((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text), 0, CityKey::MAX_LENGTH));
    }

    /**
     * @return array{points: Collection<int, PickupPoint>, more: bool}
     */
    public function list(CarrierCode $carrier, Destination $destination, string $search = '', int $limit = self::PAGE, ?int $preferred = null): array
    {
        $limit = min(self::MAX_LIMIT, max(1, $limit));
        $query = $this->query($carrier, $destination);

        foreach (array_slice(array_filter(explode(' ', self::normalize(mb_substr($search, 0, 100)))), 0, 5) as $word) {
            // The normalised text has no wildcards.
            $query->where('address_key', 'like', '%'.$word.'%');
        }

        if ($preferred !== null) {
            $query->orderByRaw('case when id = ? then 0 else 1 end', [$preferred]);
        }

        $points = $query->orderBy('address')->orderBy('id')->limit($limit + 1)->get(self::COLUMNS);

        return ['points' => $points->take($limit), 'more' => $points->count() > $limit];
    }

    public function find(mixed $id, CarrierCode $carrier, Destination $destination): ?PickupPoint
    {
        return is_numeric($id) && (int) $id > 0 ? $this->query($carrier, $destination)->whereKey((int) $id)->first(self::COLUMNS) : null;
    }

    /**
     * DL-06: which of these services have at least one point in the city. Answered by `delivery_cities`, from the cache.
     *
     * @param  list<CarrierCode>  $carriers
     * @return list<string> carrier codes
     */
    public function carriersWithPoints(array $carriers, Destination $destination): array
    {
        $present = $this->cities->carriersOf($destination->regionCode, $destination->cityKey);

        return array_values(array_filter(array_map(fn (CarrierCode $c): string => $c->value, $carriers), fn (string $c): bool => array_key_exists($c, $present)));
    }

    /**
     * PP-08: the points of the map, at most 500.
     *
     * @return list<array{id: int, code: string, name: string, address: string, lat: string, lon: string, work: string}>
     */
    public function mapPoints(CarrierCode $carrier, Destination $destination): array
    {
        return array_values($this->query($carrier, $destination)->whereNotNull('lat')->whereNotNull('lon')
            ->orderBy('address')->orderBy('id')->limit(self::MAP_LIMIT)
            ->get(['id', 'code', 'name', 'address', 'lat', 'lon', 'work_time'])
            ->map(fn (PickupPoint $p): array => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'address' => $p->address, 'lat' => (string) $p->lat, 'lon' => (string) $p->lon, 'work' => (string) $p->work_time])
            ->all());
    }

    /** PP-07: why this point cannot take the parcel; null = it can. */
    public function unfit(PickupPoint $point, ?Parcel $parcel): ?string
    {
        if ($parcel === null) {
            return null;
        }

        if ($point->max_weight_g !== null && $parcel->weightG > $point->max_weight_g) {
            return __('delivery.pickup.too_heavy');
        }

        if ($point->max_side_mm !== null && max($parcel->lengthMm, $parcel->widthMm, $parcel->heightMm) > $point->max_side_mm) {
            return __('delivery.pickup.too_big');
        }

        return null;
    }

    /**
     * PP-09, DL-12: what the order keeps; readable after the point is gone.
     *
     * @return array<string, string|null>
     */
    public function snapshot(PickupPoint $point): array
    {
        return ['name' => $point->name, 'city' => $point->city, 'address' => $point->address, 'work_time' => $point->work_time, 'phone' => $point->phone];
    }

    /** PP-09: the line that goes to `orders.delivery_address`, so mails, PDF and exports show the point. */
    public function addressLine(PickupPoint $point): string
    {
        return __('delivery.pickup.address_line', ['carrier' => $point->carrier->label(), 'city' => $point->city, 'address' => $point->address]);
    }

    /** @return Builder<PickupPoint> */
    private function query(CarrierCode $carrier, Destination $destination): Builder
    {
        return PickupPoint::query()
            ->where('carrier', $carrier->value)->where('city_key', $destination->cityKey)->where('is_active', true)
            ->where('region_code', $destination->regionCode)->where('hidden_by_staff', false);
    }
}
