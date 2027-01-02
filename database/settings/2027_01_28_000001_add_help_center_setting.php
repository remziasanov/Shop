<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Stage 37 (TZ 47.4, HN-10): «Справка» is on after the update (D-429, D-433).
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('help.center_enabled', true);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('help.center_enabled');
    }
};
