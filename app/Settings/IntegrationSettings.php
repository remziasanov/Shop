<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\ApiJournalMode;
use App\Enums\ExchangeOrdersBundles;
use App\Enums\ExchangeOrdersDocumentTotal;
use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeOrdersSchedule;
use App\Enums\SignInIpMode;
use App\Services\Integrations\IntegrationSettingsWriter;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Интеграции» (stage 36, TZ 46.10): webhooks, API, exchange, tags and rules. Every function is off after an
 * update (NF-173). Saved through {@see IntegrationSettingsWriter}.
 */
class IntegrationSettings extends Settings
{
    // WH-01.
    public bool $webhooks_enabled;

    // WH-01: set once when the function is first switched on.
    public bool $webhooks_seen;

    // WH-08.
    public int $webhook_disable_after_hours;

    // WH-12.
    public int $webhook_journal_days;

    // API-01.
    public bool $api_enabled;

    // API-01.
    public bool $api_seen;

    // API-02: 30, 90, 365 or 0 (no expiry).
    public int $api_token_days;

    // API-10: reads per token; writes are half.
    public int $api_rate_per_minute;

    // API-08: 0 = no check.
    public int $api_max_price_change_percent;

    // API-12.
    public ApiJournalMode $api_journal;

    // API-12.
    public int $api_journal_days;

    // API-12.
    public SignInIpMode $api_ip_mode;

    // IX-01.
    public bool $exchange_enabled;

    // IX-01.
    public bool $exchange_import_enabled;

    // IX-01.
    public bool $exchange_orders_enabled;

    // IX-01.
    public bool $exchange_seen;

    // IX-03.
    public int $exchange_max_mb;

    // IX-03.
    public int $exchange_max_unpacked_mb;

    // IX-06.
    public int $exchange_max_rows;

    // IX-06.
    public int $exchange_max_error_percent;

    // IX-06.
    public int $exchange_max_zero_percent;

    // IX-06.
    public int $exchange_max_price_change_percent;

    // IX-08.
    public ExchangeOrdersFormat $exchange_orders_format;

    /**
     * IX-08: OrderType values.
     *
     * @var list<string>
     */
    public array $exchange_orders_types;

    /**
     * IX-08: OrderStatus values; all but new and cancelled.
     *
     * @var list<string>
     */
    public array $exchange_orders_statuses;

    // IX-08.
    public bool $exchange_orders_contacts;

    // IX-08.
    public ExchangeOrdersBundles $exchange_orders_bundles;

    // IX-08: the CommerceML document sum, without the part a gift certificate paid or the full total of the request.
    public ExchangeOrdersDocumentTotal $exchange_orders_document_total;

    // IX-09.
    public ExchangeOrdersSchedule $exchange_orders_schedule;

    // IX-09.
    public int $exchange_orders_keep;

    // IX-09.
    public int $exchange_notify_after;

    // IX-10.
    public int $exchange_journal_days;

    /**
     * IX-08: where the next order export of the shop (button and schedule) starts, [updated_at, id]; null: from the
     * beginning. Written by the export only.
     *
     * @phpstan-var array{0: string, 1: int}|null
     */
    public ?array $exchange_orders_cursor;

    /**
     * IX-09: how far the receiver of `GET /api/v1/orders/export` has read, [updated_at, id]; null: the API has given no
     * file. Written by the API only; used with the position above to tell what the export will still bring.
     *
     * @phpstan-var array{0: string, 1: int}|null
     */
    public ?array $exchange_orders_api_cursor;

    // IX-09: when the position above last moved (ISO 8601). Written by the API only.
    public ?string $exchange_orders_api_read_at;

    // NF-178: without it customer contacts never leave the shop.
    public bool $integrations_policy_ack;

    // AR-01.
    public bool $tags_enabled;

    // AR-01.
    public bool $automation_enabled;

    // AR-01.
    public bool $automation_seen;

    // AR-06.
    public int $automation_hourly_cap;

    // AR-07.
    public int $automation_journal_days;

    public static function group(): string
    {
        return 'integrations';
    }
}
