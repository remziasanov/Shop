<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-115: the settings of TZ section 41. Every switch is off.
 */
return new class extends SettingsMigration
{
    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'consent_enabled' => false,
            'consent_label' => 'Хочу получать новости и предложения магазина по электронной почте и в Telegram',
            'consent_page_id' => null,
            'legal_checks' => [],
            'email_per_hour' => 30,
            'email_per_day' => 200,
            'telegram_per_minute' => 20,
            'send_from' => '10:00',
            'send_to' => '20:00',
            'send_weekdays' => [1, 2, 3, 4, 5, 6, 7],
            'customer_interval_days' => 3,
            'ad_label' => '',
            'reply_to' => '',
            'adult_in_messages' => false,
            'attribution_days' => 7,
            'log_retention_months' => 12,
            'consent_log_keep_months' => 12,
            'segments_enabled' => false,
            'abandoned_cart_enabled' => false,
            'abandoned_cart_email' => true,
            'abandoned_cart_telegram' => false,
            'abandoned_cart_delay_hours' => 3,
            'abandoned_cart_min_total' => '0.00',
            'abandoned_cart_interval_days' => 14,
            'abandoned_cart_single_channel' => false,
            'abandoned_cart_promo_enabled' => false,
            'abandoned_cart_promo_type' => 'percent',
            'abandoned_cart_promo_value' => '5.00',
            'abandoned_cart_promo_days' => 7,
            'abandoned_cart_promo_min_total' => '0.00',
            'abandoned_cart_promo_stackable' => false,
            'abandoned_cart_promo_interval_days' => 60,
            'chains_enabled' => false,
            'chain_welcome_enabled' => false,
            'chain_winback_enabled' => false,
            'chain_repeat_enabled' => false,
            'welcome_delay_hours' => 1,
            'winback_days' => 90,
            'winback_max_days' => 365,
            'repeat_days' => 30,
            'repeat_category_ids' => [],
            'chains_per_day' => 50,
            'chain_options' => [],
            'mailings_enabled' => false,
            'mailing_min_interval_days' => 7,
            'allowed_link_hosts' => [],
            'mail_templates_enabled' => false,
            'consent_text_id' => null,
            'email_paused_until' => null,
            'email_pause_reason' => null,
            'email_last_paused_at' => null,
            'email_error_streak' => 0,
            'email_refusal_streak' => 0,
            'telegram_paused_until' => null,
            'chain_enabled_at' => [],
            'mailings_last_run_at' => null,
            'reengage_last_run_at' => null,
            'stats_calculated_at' => null,
        ];
    }

    public function up(): void
    {
        foreach ($this->defaults() as $name => $value) {
            $this->migrator->add('reengagement.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->defaults()) as $name) {
            $this->migrator->delete('reengagement.'.$name);
        }
    }
};
