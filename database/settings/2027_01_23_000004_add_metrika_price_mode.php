<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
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
        Stage36RollbackGuard::assertAllowed();

        $this->migrator->deleteIfExists('marketing.metrika_price_mode');
    }
};
