<?php

declare(strict_types=1);

return [

    // TG-10: outgoing Telegram message limits (25/s total, 1/s per chat, 20/min work chat). Only the test suite turns them
    // off (phpunit.xml), because the sync queue cannot release a job for later.
    'telegram_rate_limits' => (bool) env('TELEGRAM_RATE_LIMITS', true),

    /*
    |--------------------------------------------------------------------------
    | Admin panel path
    |--------------------------------------------------------------------------
    | URL prefix of the Filament admin panel (D-004).
    */
    'admin_path' => env('ADMIN_PATH', 'admin'),

    /*
    |--------------------------------------------------------------------------
    | Hosts (D-057)
    |--------------------------------------------------------------------------
    | canonical_host_redirect: in production the www./bare twin of the APP_URL host is redirected to APP_URL.
    | extra_hosts: additional trusted hosts (SHOP_EXTRA_HOSTS, comma separated), e.g. the Beget technical domain.
    */
    'canonical_host_redirect' => true,
    'extra_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('SHOP_EXTRA_HOSTS', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Sitemap directory (SF-82)
    |--------------------------------------------------------------------------
    | Where sitemap.xml is written, relative to the project root; null = public/.
    */
    'sitemap_dir' => env('SITEMAP_DIR') ? base_path((string) env('SITEMAP_DIR')) : null,

    // The file locked while the sitemap is written; tests give every process its own.
    'sitemap_lock_path' => env('SITEMAP_LOCK_PATH') ? base_path((string) env('SITEMAP_LOCK_PATH')) : storage_path('framework/sitemap.lock'),

    /*
    | TTL in seconds of the cache lock around sitemap generation (D-056); must exceed the longest run on a large catalog.
    */
    'sitemap_lock_seconds' => 300,

    /*
    | How long one job of the preparation of a mailing works before it queues its continuation (ML-16, NF-117); the job
    | itself times out after 40 s. Tests set 0 to see the chain.
    */
    'mailing_step_seconds' => 25,

    // A job that issues personal codes ends after this long, so that the service jobs of the queue get their turn.
    'mailing_code_seconds' => 10,

    /*
    | Queue a sitemap rebuild when a change decides what a guest sees (groups, categories, pages, products; CG-15).
    | Switched off in phpunit.xml: the sync queue would rebuild the file on every model save.
    */
    'sitemap_rebuild_on_change' => env('SITEMAP_REBUILD_ON_CHANGE', true),

    /*
    | IndexNow service address (FD-15, D-229). Deliberately not editable in the admin panel: it would let the panel send
    | requests to an arbitrary address.
    */
    'indexnow_endpoint' => 'https://yandex.com/indexnow',

    /*
    |--------------------------------------------------------------------------
    | Yandex Metrika (AN-02)
    |--------------------------------------------------------------------------
    | The counter is printed in production only; this switches it on elsewhere (tests, a local check).
    */
    'metrika_any_environment' => (bool) env('METRIKA_ANY_ENVIRONMENT', false),

    /*
    |--------------------------------------------------------------------------
    | Scheduler heartbeat file (AD-11)
    |--------------------------------------------------------------------------
    | Relative to the project root; null = storage/app/heartbeat. Tests point it to a scratch file.
    */
    'heartbeat_path' => env('HEARTBEAT_PATH') ? base_path((string) env('HEARTBEAT_PATH')) : null,

    /*
    |--------------------------------------------------------------------------
    | Price boundaries last-run file (PR-02)
    |--------------------------------------------------------------------------
    | Relative to the project root; null = storage/app/pricing-boundaries-last-run. Tests point it to a scratch file.
    */
    'pricing_boundaries_path' => env('PRICING_BOUNDARIES_PATH') ? base_path((string) env('PRICING_BOUNDARIES_PATH')) : null,

    /*
    |--------------------------------------------------------------------------
    | Bulk price change limit
    |--------------------------------------------------------------------------
    | Largest selection of products one bulk price change accepts (AD-42, D-032).
    */
    'bulk_price_max_selection' => 20_000,

    /*
    |--------------------------------------------------------------------------
    | Exports (EX-01, EX-03)
    |--------------------------------------------------------------------------
    | Up to `export_sync_limit` rows a file is built in the request, larger exports run in the queue.
    | Export files are kept for `export_retention_days` days.
    */
    'export_sync_limit' => 2_000,

    'export_retention_days' => 7,

    /*
    | Largest selection of products "Export to Excel" accepts (AD-42).
    */
    'export_max_selection' => 20_000,

    /*
    | Total uncompressed size (MB) of photos an import ZIP may contain (IM-02, zip bomb guard).
    */
    'import_media_max_total_mb' => 512,

    /*
    | Days import files (source, ZIP, errors report) are kept (IM-13).
    */
    'import_retention_days' => 30,

    /*
    | Days the admin action journal is kept (RB-12).
    */
    'audit_retention_days' => 365,

    /*
    |--------------------------------------------------------------------------
    | Messengers (MB-10)
    |--------------------------------------------------------------------------
    | Username of the shop's Telegram bot without «@» (TELEGRAM_BOT_USERNAME). It is a config value until the bot
    | settings of stage 17 exist; with no value the «Написать в Telegram» button is not rendered.
    */
    'telegram_bot_username' => env('TELEGRAM_BOT_USERNAME'),

];
