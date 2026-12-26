<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * LP-26: the reminder about points in Telegram, on by default: the reminder itself has its own switch.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('telegram.notify_loyalty', true);
    }

    public function down(): void
    {
        $this->migrator->delete('telegram.notify_loyalty');
    }
};
