<?php

declare(strict_types=1);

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
        $this->migrator->deleteIfExists('integrations.exchange_orders_cursor');
    }
};
