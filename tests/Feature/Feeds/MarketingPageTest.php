<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\FeedAdultMode;
use App\Enums\FeedCategoryMode;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Jobs\BuildYmlFeed;
use App\Models\AdminAuditEntry;
use App\Models\Category;
use App\Models\FeedBuild;
use App\Models\User;
use App\Settings\MarketingSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    config(['app.url' => 'https://shop.test']);
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->admin()->create());
});

function freshMarketing(): MarketingSettings
{
    app()->forgetInstance(MarketingSettings::class);

    return app(MarketingSettings::class);
}

it('saves the feed, IndexNow and search fields with their types (FD-02, FD-15, FD-26)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();

    Livewire::test(ManageMarketingSettings::class)
        ->fillForm([
            'feed_enabled' => true,
            'feed_category_mode' => FeedCategoryMode::Only->value,
            'feed_category_ids' => [(string) $category->id],
            'feed_in_stock_only' => false,
            'feed_adult_mode' => FeedAdultMode::Mark->value,
            'feed_interval_hours' => 12,
            'feed_sales_notes' => '  Предоплата ',
            'feed_company_name' => '',
            'indexnow_enabled' => true,
            'llms_enabled' => false,
            'llms_intro' => '',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = freshMarketing();
    expect($settings->feed_enabled)->toBeTrue()
        ->and($settings->feed_category_mode)->toBe(FeedCategoryMode::Only)
        ->and($settings->feed_category_ids)->toBe([$category->id])
        ->and($settings->feed_adult_mode)->toBe(FeedAdultMode::Mark)
        ->and($settings->feed_interval_hours)->toBe(12)
        ->and($settings->feed_sales_notes)->toBe('Предоплата')
        ->and($settings->feed_company_name)->toBeNull()
        ->and($settings->llms_enabled)->toBeFalse()
        ->and($settings->llms_intro)->toBeNull()
        ->and($settings->indexnow_key)->toMatch('/^[a-f0-9]{32}$/');
    Queue::assertPushed(BuildYmlFeed::class, 1);

    // A second save with the stored enum state keeps the key and the values.
    $key = $settings->indexnow_key;
    Livewire::test(ManageMarketingSettings::class)->assertFormSet(['indexnow_key' => $key])->call('save')->assertHasNoFormErrors();
    expect(freshMarketing()->indexnow_key)->toBe($key)->and(freshMarketing()->feed_category_mode)->toBe(FeedCategoryMode::Only);
});

it('removes the published file when the feed is switched off (FD-02)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    builtFeed();

    Livewire::test(ManageMarketingSettings::class)->fillForm(['feed_enabled' => false])->call('save')->assertHasNoFormErrors();

    expect(publishedFeed())->toBeNull();
});

it('shows the state of the last build and starts one from the button (FD-12)', function (): void {
    feedSettings();
    FeedBuild::factory()->create(['offers_count' => 42, 'skipped' => ['no_price' => 3]]);
    Queue::fake();

    Livewire::test(ManageMarketingSettings::class)
        ->assertSee('https://shop.test/feeds/yml.xml')
        ->assertSee('Предложений: 42')
        ->assertSee('без цены — 3')
        ->callFormComponentAction('feedActions', 'buildFeed');

    Queue::assertPushed(BuildYmlFeed::class, 1);
    expect(AdminAuditEntry::query()->where('action', AuditAction::MarketingFeedRebuild->value)->count())->toBe(1);
});

it('checks IndexNow once a minute and creates a new key, both journaled (FD-15, FD-21)', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => str_repeat('a', 32)]);
    Http::fake(['*' => Http::response('', 200)]);
    RateLimiter::clear('indexnow:check');

    $page = Livewire::test(ManageMarketingSettings::class)->assertSee('Адресов в очереди: 0')->assertSee('Ответов ещё не было');
    $page->callFormComponentAction('indexnowActions', 'checkIndexNow');
    $page->callFormComponentAction('indexnowActions', 'checkIndexNow');

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request['urlList'] === ['https://shop.test/']);
    expect(freshMarketing()->indexnow_last_response_code)->toBe(200);

    $page->callFormComponentAction('indexnowActions', 'newIndexNowKey');

    expect(freshMarketing()->indexnow_key)->not->toBe(str_repeat('a', 32))
        ->and(AdminAuditEntry::query()->where('action', 'like', 'marketing.indexnow%')->count())->toBe(2);
});

it('gives a viewer the page without the actions (NF-73)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.view']));

    Livewire::test(ManageMarketingSettings::class)
        ->assertSee('Копировать')
        ->assertDontSee('Собрать сейчас')
        ->assertDontSee('Проверить')
        ->assertDontSee('Создать новый ключ');
});

it('queues a build only when a feed setting changed (FD-02, FD-10)', function (): void {
    feedSettings(['feed_category_mode' => FeedCategoryMode::Only, 'feed_category_ids' => [Category::factory()->create()->id]]);
    Queue::fake();

    // The other tabs, and a save without any change.
    Livewire::test(ManageMarketingSettings::class)->call('save')->assertHasNoFormErrors();
    Livewire::test(ManageMarketingSettings::class)
        ->fillForm(['llms_enabled' => false, 'metrika_enabled' => true, 'metrika_counter_id' => '123456', 'source_enabled' => false])
        ->call('save')->assertHasNoFormErrors();
    Queue::assertNothingPushed();

    Livewire::test(ManageMarketingSettings::class)->fillForm(['feed_delivery' => false])->call('save')->assertHasNoFormErrors();
    Queue::assertPushed(BuildYmlFeed::class, 1);
});
