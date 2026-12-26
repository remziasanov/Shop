<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-148 (D-234): «Настройки → Сертификаты и бонусы». Every switch of a feature is off after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'certificates_enabled' => false,
        'certificate_max_amount' => 50000,
        'certificate_default_days' => 365,
        'certificate_daily_issue_limit' => 100000,
        'certificate_refund_mode' => 'proportional',
        'certificate_restore_days' => 30,
        'certificate_expiry_reminder_days' => 14,
        'certificate_balance_page' => true,
        'certificate_terms' => 'Сертификат принимается в оплату заказов в интернет-магазине. Остаток сохраняется на сертификате до окончания срока действия. Сертификат не обменивается на деньги и не пополняется.',
        'certificates_used_at' => null,
        'points_enabled' => false,
        'points_accrual_percent' => '5.00',
        'points_min_order' => 0,
        'points_accrue_on_certificate' => false,
        'points_hold_days' => 14,
        'points_expiry_days' => 365,
        'points_spend_limit_percent' => 30,
        'points_spend_min_order' => 0,
        'points_with_promo' => true,
        'points_restore_on_return' => true,
        'points_restore_days' => 14,
        'points_expiry_reminder' => false,
        'points_expiry_reminder_days' => 14,
        'points_reminder_min' => 50,
        'points_show_hints' => false,
        'points_manual_max' => 5000,
        'points_terms' => '',
        'points_used_at' => null,
        'referral_enabled' => false,
        'referral_referrer_points' => 300,
        'referral_friend_points' => 300,
        'referral_min_order' => 1000,
        'referral_cookie_days' => 30,
        'referral_order_days' => 90,
        'referral_monthly_limit' => 10,
        'referral_total_limit' => 50,
        'referral_suspicious' => 'review',
        'referral_terms' => '',
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('loyalty.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->deleteIfExists('loyalty.'.$name);
        }
    }
};
