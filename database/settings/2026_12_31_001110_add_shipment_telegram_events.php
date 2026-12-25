<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/** TK-10: the Telegram events of a parcel; they act only while tracking is on. */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('telegram.notify_shipment_arrived', true);
        $this->migrator->add('telegram.notify_shipment_courier', true);
    }

    public function down(): void
    {
        $this->migrator->delete('telegram.notify_shipment_arrived');
        $this->migrator->delete('telegram.notify_shipment_courier');
    }
};
