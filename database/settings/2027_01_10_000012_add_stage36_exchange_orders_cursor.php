<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * IX-08: the mark `exchange_orders_cursor`, where the next order export of the shop starts.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('integrations.exchange_orders_cursor', null);
    }

    public function down(): void
    {
        // Sorts after the guarding migration of the stage, so it is rolled back first: the same check, before anything.
        Stage36RollbackGuard::assertAllowed();

        $this->migrator->deleteIfExists('integrations.exchange_orders_cursor');
    }
};
