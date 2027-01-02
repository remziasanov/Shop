<?php

declare(strict_types=1);

use App\Enums\FeedAdultMode;
use App\Enums\FeedCategoryMode;
use App\Enums\ReceivingCostMode;
use App\Enums\RoundingDirection;
use App\Enums\RoundingScope;
use App\Enums\RoundingStep;
use App\Enums\SalesMode;
use App\Enums\StockDisplay;
use App\Settings\AppearanceSettings;
use App\Settings\ContentSettings;
use App\Settings\DiscountSettings;
use App\Settings\GeneralSettings;
use App\Settings\HelpSettings;
use App\Settings\HomePageSettings;
use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;
use App\Settings\NotificationSettings;
use App\Settings\PricingSettings;
use App\Settings\ReviewSettings;
use App\Settings\SalesSettings;
use App\Settings\SeoSettings;
use App\Settings\TelegramSettings;
use App\Settings\WarehouseSettings;

it('loads defaults of every settings group after migrations', function () {
    $general = app(GeneralSettings::class);
    expect($general->shop_name)->toBe('Магазин')
        ->and($general->shop_open)->toBeTrue()
        ->and($general->phones)->toBe([]);

    $appearance = app(AppearanceSettings::class);
    expect($appearance->grid_columns)->toBe(4)
        ->and($appearance->per_page)->toBe(24);

    $sales = app(SalesSettings::class);
    expect($sales->default_mode)->toBe(SalesMode::Cart)
        ->and($sales->stock_tracking)->toBeTrue()
        ->and($sales->allow_backorder)->toBeFalse()
        ->and($sales->stock_display)->toBe(StockDisplay::Presence)
        ->and($sales->reservation_hours)->toBe(48)
        ->and($sales->order_prefix)->toBe('Z')
        ->and($sales->reservation_prefix)->toBe('R')
        ->and($sales->inquiry_prefix)->toBe('Q')
        ->and($sales->delivery_methods)->toHaveCount(2)
        ->and($sales->delivery_methods[0]['name'])->toBe('Самовывоз')
        ->and($sales->delivery_methods[0]['requires_address'])->toBeFalse()
        ->and($sales->delivery_methods[1]['price'])->toBe(30000)
        ->and($sales->delivery_methods[1]['free_from'])->toBe(500000)
        ->and($sales->payment_methods)->toHaveCount(2);

    $pricing = app(PricingSettings::class);
    expect($pricing->rounding_step)->toBe(RoundingStep::None)
        ->and($pricing->rounding_direction)->toBe(RoundingDirection::Nearest)
        ->and($pricing->rounding_scope)->toBe(RoundingScope::Changed);

    $notifications = app(NotificationSettings::class);
    $telegram = app(TelegramSettings::class);
    expect($telegram->bot_token)->toBeNull()
        ->and($telegram->webhook_secret)->toBeNull()
        ->and($telegram->menu_button_text)->toBe('Магазин')
        ->and($telegram->initdata_ttl_customer)->toBe(3600)
        ->and($notifications->notify_emails)->toBe([]);

    expect(app(SeoSettings::class)->robots_txt)->toContain('User-agent: *')
        ->and(app(LegalSettings::class)->cookie_banner_enabled)->toBeTrue()
        ->and(app(HomePageSettings::class)->blocks)->toBe([]);

    // NF-73: after an update only remembering the source and llms.txt are on.
    $marketing = app(MarketingSettings::class);
    expect([$marketing->feed_enabled, $marketing->indexnow_enabled, $marketing->metrika_enabled, $marketing->metrika_webvisor])->each->toBeFalse()
        ->and([$marketing->llms_enabled, $marketing->source_enabled])->each->toBeTrue()
        ->and($marketing->feed_category_mode)->toBe(FeedCategoryMode::All)
        ->and($marketing->feed_category_ids)->toBe([])
        ->and([$marketing->feed_in_stock_only, $marketing->feed_with_photo_only, $marketing->feed_delivery, $marketing->feed_pickup])->each->toBeTrue()
        ->and($marketing->feed_adult_mode)->toBe(FeedAdultMode::Skip)
        ->and($marketing->feed_interval_hours)->toBe(6)
        ->and($marketing->metrika_price_mode->value)->toBe('buyer')
        ->and([$marketing->metrika_ecommerce, $marketing->metrika_miniapp, $marketing->metrika_require_consent])->each->toBeTrue()
        ->and([$marketing->indexnow_paused_until, $marketing->indexnow_last_response_at, $marketing->indexnow_last_response_code])->each->toBeNull()
        ->and([$marketing->feed_sales_notes, $marketing->feed_company_name, $marketing->indexnow_key, $marketing->llms_intro, $marketing->metrika_counter_id])->each->toBeNull();

    // NF-89: after an update reviews and automatic discounts are off.
    expect([app(ReviewSettings::class)->enabled, app(ReviewSettings::class)->requests_enabled, app(DiscountSettings::class)->enabled])->each->toBeFalse()
        ->and([$telegram->notify_review_status, $telegram->notify_review_reply, $telegram->notify_review_request])->each->toBeTrue();

    // NF-106: after an update all five features of stage 29 are off.
    $warehouse = app(WarehouseSettings::class);
    expect([$warehouse->journal_enabled, $warehouse->receiving_enabled, $warehouse->stocktaking_enabled, $warehouse->low_stock_enabled, $warehouse->returns_enabled])->each->toBeFalse()
        ->and([$warehouse->journal_retention_months, $warehouse->low_stock_hour, $warehouse->returns_warn_days])->toBe([24, 9, 0])
        ->and($warehouse->receiving_cost_mode)->toBe(ReceivingCostMode::Last)
        ->and($warehouse->adjustment_reasons)->toHaveCount(5)
        ->and($warehouse->adjustment_comment_reason)->toBe('Другое')
        ->and($warehouse->returns_used_at)->toBeNull();

    // NF-97: after an update the blog and collections are off; the other values are those of section 39.
    $content = app(ContentSettings::class);
    expect([$content->blog_enabled, $content->collections_enabled, $content->blog_show_author, $content->blog_rss_full_text])->each->toBeFalse()
        ->and([$content->blog_show_date, $content->blog_rss_enabled, $content->blog_in_llms, $content->collections_index_enabled, $content->collections_in_llms, $content->faq_json_ld])->each->toBeTrue()
        ->and([$content->blog_title, $content->collections_title])->toBe(['Блог', 'Подборки'])
        ->and([$content->blog_per_page, $content->blog_related_count, $content->blog_rss_count, $content->collections_index_min_products])->toBe([12, 3, 20, 1])
        ->and([$content->blog_intro, $content->blog_default_author, $content->blog_meta_title, $content->collections_meta_title])->each->toBeNull();

    // HN-01, D-429: the hints and the checklist are on after the update, nothing is ticked or hidden.
    $help = app(HelpSettings::class);
    expect([$help->hints_enabled, $help->checklist_enabled, $help->center_enabled])->each->toBeTrue()
        ->and($help->checklist_checked)->toBe([])
        ->and($help->checklist_hidden)->toBeFalse();
});

it('mentions visit statistics in the default cookie banner but keeps an edited text (NF-78)', function () {
    $old = 'Мы используем cookie, чтобы сайт работал лучше.';
    $new = 'Мы используем файлы cookie для работы корзины и, с вашего согласия, для статистики посещений.';
    // A new request: only the container instance is dropped, the settings cache stays as it is.
    $banner = function (): string {
        app()->forgetInstance(LegalSettings::class);

        return (string) app(LegalSettings::class)->cookie_banner_text;
    };
    expect($banner())->toBe($new);

    $migration = require database_path('settings/2026_12_22_000830_update_cookie_banner_text.php');
    $migration->down();
    expect($banner())->toBe($old);

    // The cache is warm with the old text: the migration itself has to clear it.
    $migration->up();
    expect($banner())->toBe($new);

    $migration->down();
    $banner();
    $settings = app(LegalSettings::class);
    $settings->cookie_banner_text = 'Свой текст';
    $settings->save();
    $migration->up();
    expect($banner())->toBe('Свой текст');
});

it('stores the telegram token encrypted', function () {
    $settings = app(TelegramSettings::class);
    $settings->bot_token = 'dummy-token';
    $settings->webhook_secret = 'dummy-secret';
    $settings->save();

    $token = DB::table('settings')->where('group', 'telegram')->where('name', 'bot_token')->value('payload');
    $secret = DB::table('settings')->where('group', 'telegram')->where('name', 'webhook_secret')->value('payload');

    expect($token)->not->toContain('dummy-token')
        ->and($secret)->not->toContain('dummy-secret')
        ->and(app(TelegramSettings::class)->bot_token)->toBe('dummy-token');
});
