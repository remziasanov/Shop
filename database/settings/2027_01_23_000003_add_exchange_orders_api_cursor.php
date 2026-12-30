<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * IX-09: the position `exchange_orders_api_cursor`, how far the order export of the API has been read.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('integrations.exchange_orders_api_cursor', null);
    }

    public function down(): void
    {
        Stage36RollbackGuard::assertAllowed();

        $this->migrator->deleteIfExists('integrations.exchange_orders_api_cursor');
    }
};
