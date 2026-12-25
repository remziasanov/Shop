<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * SH, TK, AH (parts 3 and 4 of stage 32): shipments, tracking and address hints. Nothing is switched on and no key is
 * written (NF-126, NF-131).
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        // NF-132: the services that were on when the policy box was ticked.
        'delivery.policy_services' => [],
        'delivery.track_batch' => 60,
        'delivery.track_interval_hours' => 4,
        'delivery.track_max_days' => 60,
        'delivery.track_manual' => false,
        'delivery.auto_shipped_since' => null,
        'delivery.auto_completed_since' => null,
        'delivery.auto_complete_delay_hours' => 24,
        'delivery.auto_complete_paid_only' => true,
        // TK-10: they act only while tracking is on.
        'delivery.notify_shipment_arrived' => true,
        'delivery.notify_shipment_courier' => false,
        'delivery.notify_shipment_problem' => false,
        'delivery.hints_key' => null,
        'delivery.hints_check' => null,
        'delivery.hints_daily_limit' => 8000,
        'delivery.hints_in_checkout' => true,
        'delivery.hints_in_account' => true,
        'delivery.hints_in_admin' => true,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add($name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->delete($name);
        }
    }
};
