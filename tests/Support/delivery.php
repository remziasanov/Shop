<?php

declare(strict_types=1);

use App\Enums\CarrierCode;
use App\Jobs\SyncPickupPoints;
use App\Models\DeliveryRequest;
use App\Models\DeliverySyncRun;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\CarrierConnection;
use App\Services\Delivery\PickupSync;
use App\Services\Delivery\ZoneSaver;
use App\Settings\DeliverySettings;
use Illuminate\Support\Facades\Http;

/**
 * Sets delivery settings for a test (everything is off by default).
 *
 * @param  array<string, mixed>  $values
 */
function deliverySettings(array $values = []): DeliverySettings
{
    $settings = app(DeliverySettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * Zones (and weights) on, with pickup and a zones method «Курьерская доставка» (code `zones`).
 *
 * @param  array<string, mixed>  $method  fields of the zones row
 */
function zonesShop(array $method = [], bool $weights = true): void
{
    deliverySettings(['zones_enabled' => true, 'dimensions_enabled' => $weights]);
    sales(['delivery_methods' => [
        ['code' => 'samovyvoz', 'name' => 'Самовывоз', 'description' => null, 'price' => 0, 'free_from' => null, 'requires_address' => false, 'is_active' => true],
        $method + ['code' => 'zones', 'name' => 'Курьерская доставка', 'description' => null, 'kind' => 'zones', 'price' => 0, 'free_from' => null, 'requires_address' => false, 'is_active' => true],
    ], 'min_order_amount' => 0]);
}

/**
 * A zone created through the only writer. Places are [type, region code, value]; rates are [kg or null, rubles, days
 * from, days to, extra per kg] of the method `zones`.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $places
 * @param  list<array<int, mixed>>  $rates
 * @param  array<string, mixed>  $data
 */
function makeZone(string $name, array $places = [], array $rates = [], array $data = []): DeliveryZone
{
    return app(ZoneSaver::class)->save(null, $data + [
        'name' => $name,
        'places' => array_map(fn (array $p): array => ['type' => $p[0], 'region_code' => $p[1], 'value' => $p[2]], $places),
        'rates' => array_map(fn (array $r): array => [
            'method_code' => 'zones', 'weight_to' => $r[0], 'price' => $r[1], 'days_min' => $r[2] ?? null, 'days_max' => $r[3] ?? null, 'extra_per_kg' => $r[4] ?? null,
        ], $rates),
    ], User::factory()->admin()->create());
}

/**
 * The services on with the test service connected (weights and pickup points included).
 *
 * @param  array<string, mixed>  $settings
 */
function connectedCarriers(array $settings = []): void
{
    deliverySettings($settings + [
        'dimensions_enabled' => true, 'carriers_enabled' => true, 'pickup_enabled' => true, 'fake_enabled' => true,
        'fake_secrets' => ['token' => 'test-key-1234'], 'fake_config' => ['origin_region' => '77', 'origin_city' => 'Москва'],
    ]);
    app(CarrierConnection::class)->check(CarrierCode::Fake, 1);
    DeliveryRequest::query()->delete();
}

/** @return array<string, mixed> a carrier row of the sales settings; money in kopecks */
function carrierRow(string $code, string $name, string $service, array $extra = []): array
{
    return $extra + [
        'code' => $code, 'name' => $name, 'description' => null, 'kind' => 'carrier', 'price' => 0, 'free_from' => null,
        'requires_address' => false, 'is_active' => true, 'carrier' => 'fake', 'carrier_service' => $service,
    ];
}

/**
 * Services on, with «Самовывоз», a pickup point method and a courier method of the test service, and its points loaded.
 *
 * @param  array<string, mixed>  $courier  extra fields of the courier row
 * @param  array<string, mixed>  $pickup  extra fields of the pickup row
 */
function carrierShop(array $courier = [], array $pickup = []): void
{
    connectedCarriers();
    sales(['delivery_methods' => [
        ['code' => 'samovyvoz', 'name' => 'Самовывоз', 'description' => null, 'price' => 0, 'free_from' => null, 'requires_address' => false, 'is_active' => true],
        carrierRow('pvz', 'Служба, пункт выдачи', 'pickup', $pickup),
        carrierRow('door', 'Служба, курьер', 'courier', $courier),
    ], 'min_order_amount' => 0]);
    syncPoints();
}

/** Runs the whole synchronisation of the test service (the queue is synchronous in tests). */
function syncPoints(CarrierCode $carrier = CarrierCode::Fake): DeliverySyncRun
{
    $run = app(PickupSync::class)->start($carrier);
    SyncPickupPoints::dispatchSync($run->id);

    return $run->refresh();
}

/**
 * The recorded-answer harness of the drivers (NF-137): `tests/Fixtures/carriers/{set}/{name}.json` holds the request a
 * driver is expected to send (`method`, `url` with `*` wildcards) and the answer of the service (`status`, `body`).
 * Every request without a recorded answer is blocked by `Http::preventStrayRequests()` of the test case.
 *
 * @param  list<string>  $names
 */
function fakeRecorded(string $set, array $names): void
{
    $stubs = [];

    foreach ($names as $name) {
        /** @var array{request: array{url: string}, response: array{status: int, body: mixed}} $record */
        $record = json_decode((string) file_get_contents(base_path("tests/Fixtures/carriers/{$set}/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
        $body = $record['response']['body'];
        $stubs[$record['request']['url']] = Http::response(is_string($body) ? $body : json_encode($body), $record['response']['status']);
    }

    Http::fake($stubs);
}
