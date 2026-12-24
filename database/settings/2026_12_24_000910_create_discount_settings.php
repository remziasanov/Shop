<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-89, DS-01, DS-11: «Настройки → Автоскидки». Automatic discounts are off after an update; the purchase price floor
 * is off by default.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('discounts.enabled', false);
        $this->migrator->add('discounts.floor', 'none');
    }

    public function down(): void
    {
        $this->migrator->delete('discounts.enabled');
        $this->migrator->delete('discounts.floor');
    }
};
