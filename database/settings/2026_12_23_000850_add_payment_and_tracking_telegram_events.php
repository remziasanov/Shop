<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * PS-07, TR-06: the two customer events of TZ section 37. «Оплата» is off until switched on; the tracking number event
 * is on but acts only while tracking is enabled.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('telegram.notify_payment_changed', false);
        $this->migrator->add('telegram.notify_tracking_updated', true);
    }

    public function down(): void
    {
        $this->migrator->delete('telegram.notify_payment_changed');
        $this->migrator->delete('telegram.notify_tracking_updated');
    }
};
