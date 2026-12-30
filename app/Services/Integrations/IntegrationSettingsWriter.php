<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\ApiJournalMode;
use App\Enums\AuditAction;
use App\Enums\ExchangeOrdersBundles;
use App\Enums\ExchangeOrdersDocumentTotal;
use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeOrdersSchedule;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SignInIpMode;
use App\Services\Integrations\Exchange\ExchangePositions;
use App\Services\Settings\Stage36SettingsWriter;
use App\Settings\IntegrationSettings;
use Spatie\LaravelSettings\Settings;

/**
 * Saves «Настройки → Интеграции».
 */
final class IntegrationSettingsWriter extends Stage36SettingsWriter
{
    public const SWITCHES = ['webhooks_enabled', 'api_enabled', 'exchange_enabled', 'exchange_import_enabled', 'exchange_orders_enabled', 'tags_enabled', 'automation_enabled'];

    public const API_TOKEN_DAYS = [30, 90, 365, 0];

    public const NUMBERS = [
        'webhook_disable_after_hours' => [1, 720],
        'webhook_journal_days' => [1, 365],
        'api_token_days' => [0, 365],
        'api_rate_per_minute' => [2, 600],
        'api_max_price_change_percent' => [0, 1000],
        'api_journal_days' => [1, 365],
        'exchange_max_mb' => [1, 200],
        'exchange_max_unpacked_mb' => [1, 1000],
        'exchange_max_rows' => [100, 200000],
        'exchange_max_error_percent' => [0, 100],
        'exchange_max_zero_percent' => [0, 100],
        'exchange_max_price_change_percent' => [0, 1000],
        'exchange_orders_keep' => [1, 100],
        'exchange_notify_after' => [1, 20],
        'exchange_journal_days' => [1, 365],
        'automation_hourly_cap' => [1, 10000],
        'automation_journal_days' => [1, 365],
    ];

    protected function permission(): string
    {
        return 'settings.integrations.update';
    }

    protected function action(): AuditAction
    {
        return AuditAction::IntegrationSettingsChanged;
    }

    protected function settings(): Settings
    {
        return $this->integrations();
    }

    private function integrations(): IntegrationSettings
    {
        return app(IntegrationSettings::class);
    }

    protected function keepStored(Settings $settings): void
    {
        if ($settings instanceof IntegrationSettings) {
            app(ExchangePositions::class)->keep($settings);
        }
    }

    protected function switches(): array
    {
        return self::SWITCHES;
    }

    protected function booleans(): array
    {
        return [...self::SWITCHES, 'exchange_orders_contacts', 'integrations_policy_ack'];
    }

    protected function numbers(): array
    {
        return self::NUMBERS;
    }

    protected function enums(): array
    {
        return [
            'api_journal' => ApiJournalMode::class,
            'api_ip_mode' => SignInIpMode::class,
            'exchange_orders_format' => ExchangeOrdersFormat::class,
            'exchange_orders_bundles' => ExchangeOrdersBundles::class,
            'exchange_orders_document_total' => ExchangeOrdersDocumentTotal::class,
            'exchange_orders_schedule' => ExchangeOrdersSchedule::class,
        ];
    }

    protected function lists(): array
    {
        return ['exchange_orders_types', 'exchange_orders_statuses'];
    }

    protected function marks(): array
    {
        return ['webhooks_enabled' => 'webhooks_seen', 'api_enabled' => 'api_seen', 'exchange_enabled' => 'exchange_seen', 'automation_enabled' => 'automation_seen'];
    }

    protected function check(array $values, Settings $settings): void
    {
        if (array_key_exists('api_token_days', $values) && ! in_array($values['api_token_days'], self::API_TOKEN_DAYS, true)) {
            $this->fail('api_token_days', __('integrations.errors.value'));
        }

        foreach (['exchange_orders_types' => OrderType::class, 'exchange_orders_statuses' => OrderStatus::class] as $name => $enum) {
            foreach ($values[$name] ?? [] as $value) {
                if (! is_string($value) || $enum::tryFrom($value) === null) {
                    $this->fail($name, __('integrations.errors.value'));
                }
            }
        }

        // NF-178: contacts leave the shop only after the policy names their receivers.
        $acknowledged = $values['integrations_policy_ack'] ?? $this->integrations()->integrations_policy_ack;

        if (($values['exchange_orders_contacts'] ?? false) === true && ! $this->integrations()->exchange_orders_contacts && ! $acknowledged) {
            $this->fail('exchange_orders_contacts', __('integrations.errors.policy_first'));
        }
    }
}
