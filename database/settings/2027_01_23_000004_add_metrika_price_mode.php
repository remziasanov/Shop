<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * AN-06: the unit price of the Metrika events; the default keeps what was sent before.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('marketing.metrika_price_mode', 'buyer');
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('marketing.metrika_price_mode');
    }
};
