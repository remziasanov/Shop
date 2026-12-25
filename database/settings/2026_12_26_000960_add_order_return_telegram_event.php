<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * RT-19: «Оформлен возврат» in Telegram, off until the owner switches it on.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('telegram.notify_order_returned', false);
    }

    public function down(): void
    {
        $this->migrator->delete('telegram.notify_order_returned');
    }
};
