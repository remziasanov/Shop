<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\SignInIpMode;
use App\Enums\StaffTwoFactorScope;
use App\Services\Users\SecuritySettingsWriter;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Безопасность» (NF-163, D-234). The second step of the staff sign-in and the sign-in journal are off
 * after an update. Saved only through {@see SecuritySettingsWriter}.
 */
class SecuritySettings extends Settings
{
    public bool $two_factor_enabled;

    public StaffTwoFactorScope $two_factor_required_for;

    public int $two_factor_grace_days;

    public int $remember_days;

    public bool $sign_in_journal_enabled;

    /** LJ-01: set once when the journal is first switched on. */
    public bool $sign_in_journal_seen;

    public SignInIpMode $sign_in_ip_mode;

    public int $sign_in_retention_days;

    public bool $new_device_notice;

    public bool $lockout_enabled;

    public int $lockout_attempts;

    public int $lockout_minutes;

    public bool $lockout_by_network;

    public bool $lockout_changes_need_code;

    public static function group(): string
    {
        return 'security';
    }
}
