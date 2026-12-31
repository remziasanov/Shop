<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * RT-16: `returns_used_at` is locked, so `Settings::save()` of a warehouse settings object loaded before the first
 * posting (or taken from an old cache) cannot write its empty value over the mark. The posting writes the row through
 * the repository, which ignores the lock. The migrator has no method for locks, hence the repository.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        SettingsRepositoryFactory::create()->lockProperties('warehouse', ['returns_used_at']);
    }

    public function down(): void
    {
        SettingsRepositoryFactory::create()->unlockProperties('warehouse', ['returns_used_at']);
    }
};
