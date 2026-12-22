<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * BS-03, TN-02: the «back in stock» event of the Telegram notifications, on by default.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('telegram.notify_back_in_stock', true);
    }

    public function down(): void
    {
        $this->migrator->delete('telegram.notify_back_in_stock');
    }
};
