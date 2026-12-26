<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PickupPointType;
use App\Enums\ProductKind;
use App\Models\Category;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PickupPoint;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Delivery\CityKey;
use App\Services\Delivery\Destination;
use App\Services\Delivery\OrderDeliveryRecorder;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Delivery\Shipments\ShipmentDemo;
use App\Services\Delivery\ZoneCatalog;
use App\Services\Delivery\ZoneSaver;
use App\Services\Users\PermissionService;
use App\Settings\DeliverySettings;
use App\Settings\SalesSettings;
use Throwable;

/**
 * NF-136: demo data of TZ section 42: weights, three zones with tariffs of an inactive method, twelve points of the test
 * service and two finished shipments. No switch is turned on, no key is written and nothing is sent. On a shop with real
 * orders only the weights and the zones are added.
 */
final class DemoDeliverySeeder
{
    public const METHOD_CODE = 'demo-zones';

    public const POINT_PREFIX = 'DEMO-';

    /** name => [places, is_default, [weight, price, days from, days to]] */
    private const ZONES = [
        'Свой город' => [[['city', '16', 'казань']], false, [[1, '200', 1, 2], [5, '300', 1, 2], [20, '500', 2, 3]]],
        'Область' => [[['region', '16', '']], false, [[1, '300', 2, 3], [5, '450', 2, 3], [20, '750', 3, 4]]],
        'Остальная Россия' => [[], true, [[1, '450', 3, 7], [5, '700', 3, 7], [20, '1200', 5, 10]]],
    ];

    /** city, region code, streets */
    private const CITIES = [
        'Москва' => ['77', ['ул. Тверская, 7', 'Ленинградский проспект, 68', 'ул. Арбат, 21', 'ул. Профсоюзная, 45']],
        'Казань' => ['16', ['ул. Баумана, 36', 'проспект Ямашева, 46', 'ул. Ленина, 10', 'ул. Декабристов, 85']],
        'Самара' => ['63', ['ул. Ленина, 10', 'ул. Ново-Садовая, 160', 'Московское шоссе, 81', 'Комсомольская площадь, 1']],
    ];

    public function __construct(
        private readonly SalesSettings $sales,
        private readonly DeliverySettings $delivery,
        private readonly ZoneSaver $zones,
        private readonly OrderDeliveryRecorder $recorder,
        private readonly ShipmentDemo $shipments,
        private readonly PermissionService $permissions,
    ) {}

    /** @return list<string> warnings */
    public function run(): array
    {
        $warnings = [];
        $this->weights();
        // The zone service refuses while zones are off: on in memory for this write only, never saved (D-234).
        $enabled = $this->delivery->zones_enabled;
        $this->delivery->zones_enabled = true;

        try {
            $this->zonesAndMethod($warnings);
        } finally {
            $this->delivery->zones_enabled = $enabled;
        }

        if (! $this->hasRealOrders()) {
            $this->points();
            $this->shipments();
        }

        return $warnings;
    }

    /** Removes what has no owner of its own; weights go with the demo products, shipments with the demo orders. */
    public function fresh(): void
    {
        PickupPoint::query()->where('carrier', CarrierCode::Fake->value)->where('code', 'like', self::POINT_PREFIX.'%')->delete();
        $zones = DeliveryZone::query()->whereIn('name', array_keys(self::ZONES))
            ->whereHas('rates', fn ($query) => $query->where('method_code', self::METHOD_CODE))->get();

        foreach ($zones as $zone) {
            $zone->delete();
        }

        app(ZoneCatalog::class)->flush();
        $rows = array_values(array_filter($this->sales->delivery_methods, fn (array $row): bool => ($row['code'] ?? null) !== self::METHOD_CODE));

        if (count($rows) !== count($this->sales->delivery_methods)) {
            $this->sales->delivery_methods = $rows;
            $this->sales->save();
        }
    }

    private function weights(): void
    {
        $products = Product::query()->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')->whereNull('weight_g')->where('kind', ProductKind::Simple->value)->orderBy('id')->get(['id']);

        foreach ($products as $index => $product) {
            // Every third product keeps the weight of its category, so the chain can be seen.
            if ($index % 3 !== 0) {
                Product::query()->whereKey($product->id)->toBase()->update(['weight_g' => 200 + ($index % 10) * 150, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 50 + ($index % 4) * 20]);
            }
        }

        foreach (Category::query()->where('slug', 'like', DemoCatalogSeeder::SLUG_PREFIX.'%')->whereNull('default_weight_g')->orderBy('id')->limit(2)->get() as $i => $category) {
            Category::query()->whereKey($category->id)->toBase()->update(['default_weight_g' => 250 + $i * 500]);
        }
    }

    /**
     * @param  list<string>  $warnings
     */
    private function zonesAndMethod(array &$warnings): void
    {
        $actor = User::query()->where('is_active', true)->orderBy('id')->get()
            ->first(fn (User $user): bool => $this->permissions->allows($user, 'delivery_zones.create'));

        if ($actor === null || DeliveryZone::query()->exists()) {
            return;
        }

        $rows = $this->sales->delivery_methods;

        if (array_filter($rows, fn (array $row): bool => ($row['code'] ?? null) === self::METHOD_CODE) === []) {
            $rows[] = ['code' => self::METHOD_CODE, 'name' => 'Курьер по зонам (демо)', 'description' => null, 'kind' => 'zones', 'price' => 0, 'free_from' => null, 'requires_address' => true, 'is_active' => false];
            $this->sales->delivery_methods = $rows;
            $this->sales->save();
        }

        foreach (self::ZONES as $name => [$places, $default, $rates]) {
            try {
                $this->zones->save(null, [
                    'name' => $name,
                    'is_default' => $default,
                    'places' => array_map(fn (array $p): array => ['type' => $p[0], 'region_code' => $p[1], 'value' => $p[2]], $places),
                    'rates' => array_map(fn (array $r): array => ['method_code' => self::METHOD_CODE, 'weight_to' => $r[0], 'price' => $r[1], 'days_min' => $r[2], 'days_max' => $r[3], 'extra_per_kg' => null], $rates),
                ], $actor);
            } catch (Throwable $e) {
                $warnings[] = 'demo zone '.$name.': '.$e->getMessage();
            }
        }
    }

    private function points(): void
    {
        $number = 0;

        foreach (self::CITIES as $city => [$region, $streets]) {
            foreach ($streets as $street) {
                $number++;
                PickupPoint::query()->updateOrCreate(
                    ['carrier' => CarrierCode::Fake->value, 'code' => self::POINT_PREFIX.$number],
                    [
                        'type' => PickupPointType::Office, 'name' => 'Демо-пункт '.$number, 'region_code' => $region, 'city' => $city, 'city_key' => CityKey::of($city),
                        'address' => $street, 'address_key' => PickupPointSearch::normalize($street), 'work_time' => 'Ежедневно 10:00–20:00', 'is_active' => true, 'synced_at' => now(),
                    ],
                );
            }
        }
    }

    private function shipments(): void
    {
        $orders = Order::query()->where('customer_email', 'like', 'demo-order-%@example.com')->where('type', OrderType::Order->value)->where('status', OrderStatus::Completed->value)
            ->whereNotIn('id', Shipment::query()->select('order_id'))->orderBy('id')->limit(2)->get();

        if (Shipment::query()->whereHas('order', fn ($q) => $q->where('customer_email', 'like', 'demo-order-%@example.com'))->exists()) {
            return;
        }

        foreach ($orders as $order) {
            $destination = Destination::make('16', 'Казань', '420000');

            if ($destination === null || OrderDelivery::query()->where('order_id', $order->id)->exists()) {
                continue;
            }

            $this->recorder->forShipment($order, $destination, CarrierCode::Fake, CarrierService::Courier);
            $this->shipments->create($order->id, $order->tracking_number, $order->created_at ?? now()->subDays(10));
        }
    }

    private function hasRealOrders(): bool
    {
        return Order::withTrashed()->where(fn ($q) => $q->whereNull('customer_email')->orWhere('customer_email', 'not like', 'demo-order-%@example.com'))->exists();
    }
}
