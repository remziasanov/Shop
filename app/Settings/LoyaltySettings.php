<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\CertificateRefundMode;
use App\Enums\ReferralSuspicious;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Сертификаты и бонусы» (NF-148, D-234, D-340). The three features have switches of their own and all
 * are off after an update; `*_used_at` marks that a feature has data (set once, never by a form).
 */
class LoyaltySettings extends Settings
{
    public bool $certificates_enabled;

    public int $certificate_max_amount;

    /** 0 = no expiry. */
    public int $certificate_default_days;

    /** 0 = no limit. */
    public int $certificate_daily_issue_limit;

    // GC-22. A doc block without `@var` would switch off the enum cast, so this is a line comment.
    public CertificateRefundMode $certificate_refund_mode;

    public int $certificate_restore_days;

    public int $certificate_expiry_reminder_days;

    public bool $certificate_balance_page;

    public string $certificate_terms;

    public ?string $certificates_used_at;

    /** GC-25: the day of the last reminder run, written by the command only. */
    public ?string $certificates_reminded_on;

    public bool $points_enabled;

    /** LP-26: the day of the last reminder run, written by the command only. */
    public ?string $points_reminded_on;

    public string $points_accrual_percent;

    public int $points_min_order;

    public bool $points_accrue_on_certificate;

    public int $points_hold_days;

    public int $points_expiry_days;

    public int $points_spend_limit_percent;

    public int $points_spend_min_order;

    public bool $points_with_promo;

    public bool $points_restore_on_return;

    public int $points_restore_days;

    public bool $points_expiry_reminder;

    public int $points_expiry_reminder_days;

    public int $points_reminder_min;

    public bool $points_show_hints;

    public int $points_manual_max;

    public string $points_terms;

    public ?string $points_used_at;

    public bool $referral_enabled;

    public int $referral_referrer_points;

    public int $referral_friend_points;

    public int $referral_min_order;

    public int $referral_cookie_days;

    public int $referral_order_days;

    public int $referral_monthly_limit;

    public int $referral_total_limit;

    // LP-41. Line comment, as above.
    public ReferralSuspicious $referral_suspicious;

    public string $referral_terms;

    /** LP-42: cancelling a return re-creates the bonus the return had cancelled. */
    public bool $referral_restore_on_return_cancel;

    /** Written by the referral services only (NF-151): there is at least one invitation. */
    public ?string $referral_used_at;

    public static function group(): string
    {
        return 'loyalty';
    }
}
