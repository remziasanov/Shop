<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-163 (D-234): «Настройки → Безопасность». Everything is off after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'two_factor_enabled' => false,
        'two_factor_required_for' => 'admin_level',
        'two_factor_grace_days' => 7,
        'remember_days' => 0,
        'sign_in_journal_enabled' => false,
        'sign_in_journal_seen' => false,
        'sign_in_ip_mode' => 'full',
        'sign_in_retention_days' => 90,
        'new_device_notice' => false,
        'lockout_enabled' => false,
        'lockout_attempts' => 10,
        'lockout_minutes' => 15,
        'lockout_by_network' => true,
        'lockout_changes_need_code' => false,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('security.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->deleteIfExists('security.'.$name);
        }
    }
};
