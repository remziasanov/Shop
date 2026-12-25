<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-138 (D-234): «Настройки → Каталог → Комплекты». Every switch of a feature is off after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'bundles_enabled' => false,
        'together_enabled' => false,
        'bundle_max_items' => 10,
        'bundle_show_parts' => true,
        'bundle_show_on_parts' => false,
        'bundle_counts_as_discounted' => true,
        'bundle_feed_enabled' => false,
        'together_card_limit' => 3,
        'bundles_used_at' => null,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('catalog.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->deleteIfExists('catalog.'.$name);
        }
    }
};
