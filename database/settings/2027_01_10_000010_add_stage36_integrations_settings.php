<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-173 (D-234): the defaults of «Настройки → Интеграции» (TZ 46.10). Every function is off after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'webhooks_enabled' => false,
        'webhooks_seen' => false,
        'webhook_disable_after_hours' => 36,
        'webhook_journal_days' => 30,
        'api_enabled' => false,
        'api_seen' => false,
        'api_token_days' => 365,
        'api_rate_per_minute' => 60,
        'api_max_price_change_percent' => 0,
        'api_journal' => 'writes',
        'api_journal_days' => 30,
        'api_ip_mode' => 'full',
        'exchange_enabled' => false,
        'exchange_import_enabled' => false,
        'exchange_orders_enabled' => false,
        'exchange_seen' => false,
        'exchange_max_mb' => 20,
        'exchange_max_unpacked_mb' => 200,
        'exchange_max_rows' => 50_000,
        'exchange_max_error_percent' => 10,
        'exchange_max_zero_percent' => 50,
        'exchange_max_price_change_percent' => 50,
        'exchange_orders_format' => 'xlsx',
        'exchange_orders_types' => ['order'],
        'exchange_orders_statuses' => ['confirmed', 'ready', 'shipped', 'completed', 'reserved', 'expired', 'in_progress', 'closed'],
        'exchange_orders_contacts' => false,
        'exchange_orders_bundles' => 'bundle',
        'exchange_orders_schedule' => 'off',
        'exchange_orders_keep' => 10,
        'exchange_notify_after' => 3,
        'exchange_journal_days' => 90,
        'integrations_policy_ack' => false,
        'tags_enabled' => false,
        'automation_enabled' => false,
        'automation_seen' => false,
        'automation_hourly_cap' => 200,
        'automation_journal_days' => 30,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('integrations.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->deleteIfExists('integrations.'.$name);
        }
    }
};
