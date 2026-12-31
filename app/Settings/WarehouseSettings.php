<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\ReceivingCostMode;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Склад и возвраты» (NF-106, D-234, D-285). All five main switches are off after an update; while a main
 * switch is off nothing else of that feature acts. The stock journal is written whatever the switches say (D-274).
 */
class WarehouseSettings extends Settings
{
    /** SJ-10: the interface of the journal only. */
    public bool $journal_enabled;

    /** SJ-16: 0 = keep forever, otherwise at least 3. */
    public int $journal_retention_months;

    /** @var list<string> SJ-11: up to 20 reasons of a manual correction. */
    public array $adjustment_reasons;

    /** SJ-11: the reason of the list that needs a comment («Другое»); empty = none does. */
    public ?string $adjustment_comment_reason;

    /** RC-01. */
    public bool $receiving_enabled;

    /** RC-07: the default of the checkbox of a new receipt. */
    public bool $receiving_update_costs;

    // RC-07. A doc block without `@var` would switch off the enum cast, so this is a line comment.
    public ReceivingCostMode $receiving_cost_mode;

    /** IV-01. */
    public bool $stocktaking_enabled;

    /** IV-05. */
    public bool $stocktaking_include_open_orders;

    /** LS-01. */
    public bool $low_stock_enabled;

    /** LS-04: the storefront label follows the unit threshold. */
    public bool $low_stock_storefront;

    /** LS-06. */
    public bool $low_stock_digest_mail;

    public bool $low_stock_digest_telegram;

    /** @var list<string> LS-06: up to 10; empty = the addresses of order notifications. */
    public array $low_stock_recipients;

    public int $low_stock_hour;

    /** @var list<int> LS-06: ISO-8601 weekdays, 1 = Monday. */
    public array $low_stock_weekdays;

    public bool $low_stock_skip_empty;

    /** LS-06: the day of the last digest (Y-m-d), written by the command. */
    public ?string $low_stock_digest_sent_on;

    /** RT-01. */
    public bool $returns_enabled;

    /** RT-02: warn after this many days since completion, 0 = do not warn. */
    public int $returns_warn_days;

    /** @var array<string, string> RT-04: ReturnReason value => default ReturnDisposition value. */
    public array $returns_dispositions;

    /** RT-17. */
    public bool $returns_release_promo;

    /** RT-19. */
    public bool $returns_notify_customer;

    /** RT-19: «Как мы вернём деньги», plain text up to 500 characters. */
    public string $returns_money_text;

    /** RT-20. */
    public bool $returns_show_in_cabinet;

    /** RT-22: plain text up to 1000 characters each. */
    public string $returns_statement_intro;

    public string $returns_statement_footer;

    /** RT-16: set by the first posted return, never cleared. Locked: `save()` does not write it. */
    public ?string $returns_used_at;

    public static function group(): string
    {
        return 'warehouse';
    }
}
