<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-126 (D-234): «Настройки → Доставка». Every switch is off after an update; keys, contracts and warehouse addresses
 * are never written by a migration.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'dimensions_enabled' => false,
        'default_weight_g' => 500,
        'default_length_mm' => 200,
        'default_width_mm' => 150,
        'default_height_mm' => 100,
        'package_weight_g' => 0,
        'zones_enabled' => false,
        'no_delivery_text' => null,
        'carriers_enabled' => false,
        'cdek_enabled' => false,
        'pochta_enabled' => false,
        'boxberry_enabled' => false,
        'yandex_enabled' => false,
        'pickup_enabled' => false,
        'pickup_map_enabled' => false,
        'shipments_enabled' => false,
        'tracking_enabled' => false,
        'auto_shipped' => false,
        'auto_completed' => false,
        'address_hints_enabled' => false,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('delivery.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->delete('delivery.'.$name);
        }
    }
};
