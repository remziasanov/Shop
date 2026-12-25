<?php

declare(strict_types=1);

use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\ZoneSaver;
use App\Settings\DeliverySettings;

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
