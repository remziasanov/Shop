<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Рассылки» (NF-115, TZ section 41). Every switch is off after an update (D-234). Money is a decimal
 * string in rubles. The last block is written by the services only, through {@see ReengagementState}; it is not part
 * of the form.
 */
class ReengagementSettings extends Settings
{
    // -- consent (SB-01, SB-04)

    public bool $consent_enabled;

    public string $consent_label;

    public ?int $consent_page_id;

    /** @var list<string> NF-121: the lawyer's steps marked as done; they change nothing. */
    public array $legal_checks;

    // -- sending (ML-03…ML-10)

    public int $email_per_hour;

    public int $email_per_day;

    public int $telegram_per_minute;

    /** ML-04: `H:i`, the application time zone. */
    public string $send_from;

    public string $send_to;

    /** @var list<int> ISO-8601, 1 = Monday. */
    public array $send_weekdays;

    public int $customer_interval_days;

    public string $ad_label;

    public string $reply_to;

    public bool $adult_in_messages;

    public int $attribution_days;

    public int $log_retention_months;

    public int $consent_log_keep_months;

    // -- segments (part 2)

    public bool $segments_enabled;

    // -- abandoned cart (part 3)

    public bool $abandoned_cart_enabled;

    public bool $abandoned_cart_email;

    public bool $abandoned_cart_telegram;

    public int $abandoned_cart_delay_hours;

    public string $abandoned_cart_min_total;

    public int $abandoned_cart_interval_days;

    public bool $abandoned_cart_single_channel;

    public bool $abandoned_cart_promo_enabled;

    public string $abandoned_cart_promo_type;

    public string $abandoned_cart_promo_value;

    public int $abandoned_cart_promo_days;

    public string $abandoned_cart_promo_min_total;

    public bool $abandoned_cart_promo_stackable;

    public int $abandoned_cart_promo_interval_days;

    // -- chains (part 3)

    public bool $chains_enabled;

    public bool $chain_welcome_enabled;

    public bool $chain_winback_enabled;

    public bool $chain_repeat_enabled;

    public int $welcome_delay_hours;

    public int $winback_days;

    public int $winback_max_days;

    public int $repeat_days;

    /** @var list<int> */
    public array $repeat_category_ids;

    public int $chains_per_day;

    // Per chain (TriggerChain value): email, telegram, segment_id, promo_mode, promo_code_id, promo_type, promo_value,
    // promo_days, promo_min_total, promo_stackable. No `@var`: the package cannot read a mixed value type.
    public array $chain_options;

    // -- mailings (part 4)

    public bool $mailings_enabled;

    public int $mailing_min_interval_days;

    /** @var list<string> ML-18: up to 20 hosts. */
    public array $allowed_link_hosts;

    // -- mail editor (part 3)

    public bool $mail_templates_enabled;

    // -- written by services only

    /** SB-08: the current row of `marketing_consent_texts`. */
    public ?int $consent_text_id;

    public ?string $email_paused_until;

    /** `errors` or `limit`. */
    public ?string $email_pause_reason;

    public ?string $email_last_paused_at;

    /** ML-07: consecutive mail server errors. */
    public int $email_error_streak;

    /** ML-07: consecutive refusals of recipients with no delivery in between. */
    public int $email_refusal_streak;

    /** ML-07: the last mail attempts, `1` a refused recipient, `0` anything else; at most ten. */
    public string $email_recent_outcomes;

    /** ML-07: deliveries seen since the last refusal that waits to be confirmed; -1 when none waits. */
    public int $email_refusal_deliveries;

    public ?string $telegram_paused_until;

    /** @var array<string, string> TC-01: chain => ISO time it was switched on. */
    public array $chain_enabled_at;

    public ?string $mailings_last_run_at;

    public ?string $reengage_last_run_at;

    public ?string $stats_calculated_at;

    public static function group(): string
    {
        return 'reengagement';
    }
}
