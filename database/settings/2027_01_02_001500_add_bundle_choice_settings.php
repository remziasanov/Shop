<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-159: «Настройки → Каталог → Комплекты → Выбор модификации в комплекте». Off after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'bundle_choice_enabled' => false,
        'bundle_choice_price_base' => 'min',
        'bundle_choice_preselect' => false,
        'bundle_choice_max_rows' => 3,
        'bundle_choice_max_variants' => 30,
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
