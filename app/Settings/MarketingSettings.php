<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\FeedAdultMode;
use App\Enums\FeedCategoryMode;
use App\Enums\MetrikaPriceMode;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Продвижение» (NF-73): the product feed, IndexNow, data for search engines and AI, Yandex Metrika and the
 * traffic source of orders. Whatever talks to an external service or publishes a file is off by default.
 */
class MarketingSettings extends Settings
{
    /** FD-02: publish the YML feed. */
    public bool $feed_enabled;

    public FeedCategoryMode $feed_category_mode;

    /**
     * Categories chosen for the `only` / `except` modes, subcategories included.
     *
     * @var list<int>
     */
    public array $feed_category_ids;

    public bool $feed_in_stock_only;

    public bool $feed_with_photo_only;

    public FeedAdultMode $feed_adult_mode;

    /** Rebuild period in hours: 1, 3, 6, 12 or 24. */
    public int $feed_interval_hours;

    public bool $feed_delivery;

    public bool $feed_pickup;

    /** `sales_notes` of every offer, up to 50 characters. */
    public ?string $feed_sales_notes;

    /** `company` of the feed; empty = the seller from the legal requisites. */
    public ?string $feed_company_name;

    /** FD-15: send changed addresses to IndexNow. */
    public bool $indexnow_enabled;

    /** 32 hexadecimal characters, created on the first enabling. Published as a file, so not a secret. */
    public ?string $indexnow_key;

    /** FD-20: sending is paused until this moment (ISO 8601). Written by the sender only, not a form field. */
    public ?string $indexnow_paused_until;

    /** FD-21: moment of the last answer of the service (ISO 8601). Written by the sender only. */
    public ?string $indexnow_last_response_at;

    /** FD-21: HTTP status of that answer; null = no answer yet or a timeout. Written by the sender only. */
    public ?int $indexnow_last_response_code;

    /** FD-26: serve /llms.txt. */
    public bool $llms_enabled;

    /** Intro paragraph of llms.txt, up to 2000 characters; empty = the home page description. */
    public ?string $llms_intro;

    /** AN-01: print the Yandex Metrika counter. */
    public bool $metrika_enabled;

    /** Digits only, 1–12 characters. */
    public ?string $metrika_counter_id;

    public bool $metrika_ecommerce;

    // AN-06: the unit price of the e-commerce events: the buyer's or the retail one.
    public MetrikaPriceMode $metrika_price_mode;

    public bool $metrika_webvisor;

    public bool $metrika_miniapp;

    /** AN-03: load the counter only after the cookie consent. */
    public bool $metrika_require_consent;

    /** AN-15: remember the traffic source of orders. */
    public bool $source_enabled;

    public static function group(): string
    {
        return 'marketing';
    }
}
