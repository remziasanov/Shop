<?php

declare(strict_types=1);

use App\Enums\CheckStatus;
use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Pages\Settings\Sections\Marketing\FeedTab;
use App\Filament\Pages\Settings\Sections\Marketing\IndexNowTab;
use App\Filament\Pages\Settings\Sections\Marketing\MetrikaTab;
use App\Filament\Pages\Settings\Sections\Marketing\SearchTab;
use App\Filament\Pages\Settings\Sections\Marketing\SourceTab;
use App\Models\FeedBuild;
use App\Models\IndexNowUrl;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\System\CheckResult;
use App\Services\System\EnvironmentChecker;
use App\Services\Users\PermissionRegistry;
use App\Settings\MarketingSettings;
use chillerlan\QRCode\QRCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/**
 * Stage 25 «Фиды и измерение» foundation (TZ section 36): settings page, rights, tables, models (NF-73, NF-79, NF-80).
 */
function stage25Check(string $key): CheckResult
{
    return collect(app(EnvironmentChecker::class)->run())->firstWhere('key', $key);
}

it('has the tables and order columns of section 36 (FD-09, FD-17, AN-16)', function (string $table, array $columns): void {
    expect(Schema::hasColumns($table, $columns))->toBeTrue();
})->with([
    ['feed_builds', ['run', 'status', 'trigger', 'cursor', 'offers_count', 'skipped', 'bytes', 'error', 'started_at', 'finished_at', 'created_at', 'updated_at']],
    ['indexnow_urls', ['path', 'path_hash', 'attempts', 'is_queued', 'sent_at', 'created_at']],
    ['orders', ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer_host', 'landing_path', 'source_seen_at']],
]);

it('rolls the stage 25 migrations back and applies them again (NF-79)', function (): void {
    $migrations = array_map(
        fn (string $name): object => require database_path('migrations/'.$name.'.php'),
        ['2026_12_22_100008_create_feed_builds_table', '2026_12_22_100009_create_indexnow_urls_table', '2026_12_22_100010_add_traffic_source_to_orders'],
    );

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    expect(Schema::hasTable('feed_builds'))->toBeFalse()
        ->and(Schema::hasTable('indexnow_urls'))->toBeFalse()
        ->and(Schema::hasColumn('orders', 'utm_source'))->toBeFalse()
        ->and(Schema::hasColumn('orders', 'source_seen_at'))->toBeFalse();

    foreach ($migrations as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('orders', ['utm_source', 'source_seen_at']))->toBeTrue()
        ->and(Schema::hasTable('feed_builds'))->toBeTrue();
})->skip(fn (): bool => Schema::getConnection()->getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL; checked there by migrate:rollback.');

it('stores a feed build with its enums and counters (FD-09)', function (): void {
    $build = FeedBuild::factory()->create(['trigger' => FeedBuildTrigger::Manual, 'skipped' => ['no_price' => 2]]);
    $running = FeedBuild::factory()->running()->create();

    expect($build->refresh()->status)->toBe(FeedBuildStatus::Completed)
        ->and($build->trigger)->toBe(FeedBuildTrigger::Manual)
        ->and($build->skipped)->toBe(['no_price' => 2])
        ->and($build->cursor)->toBe(0)
        ->and($running->refresh()->status)->toBe(FeedBuildStatus::Running)
        ->and($running->finished_at)->toBeNull()
        ->and(fn () => FeedBuild::factory()->create(['run' => $build->run]))->toThrow(UniqueConstraintViolationException::class);
});

it('keeps one queued IndexNow address per path (FD-17)', function (): void {
    $path = '/product/'.str_repeat('a', 400);
    $url = IndexNowUrl::factory()->create(['path' => $path]);

    expect($url->refresh()->path_hash)->toBe(sha1($path))
        ->and($url->attempts)->toBe(0)
        ->and($url->is_queued)->toBeTrue()
        ->and($url->sent_at)->toBeNull()
        ->and($url->created_at)->not->toBeNull()
        ->and(fn () => IndexNowUrl::factory()->create(['path' => $path]))->toThrow(UniqueConstraintViolationException::class);
});

it('keeps a sent address with its time for the daily limit (FD-20)', function (): void {
    IndexNowUrl::factory()->sent()->create();
    IndexNowUrl::factory()->create();

    expect(IndexNowUrl::query()->where('sent_at', '>=', today())->count())->toBe(1)
        ->and(IndexNowUrl::query()->where('is_queued', true)->count())->toBe(1);
});

it('stores the traffic source snapshot of a request (AN-16)', function (): void {
    $order = Order::factory()->withSource('vk', 'social')->create(['utm_campaign' => 'Весна'])->refresh();

    expect([$order->utm_source, $order->utm_medium, $order->utm_campaign, $order->landing_path])->toBe(['vk', 'social', 'Весна', '/'])
        ->and($order->source_seen_at)->not->toBeNull()
        ->and(Order::factory()->create()->refresh()->utm_source)->toBeNull()
        // The snapshot is written by OrderService only, like the promo attribution.
        ->and((new Order)->isFillable('utm_source'))->toBeFalse()
        ->and((new Order)->isFillable('source_seen_at'))->toBeFalse();
});

it('adds rights for the page, sensitive and not given to «Менеджер» (NF-73)', function (): void {
    $permissions = ['settings.marketing.view', 'settings.marketing.update'];

    expect(PermissionRegistry::all())->toContain(...$permissions)
        ->and(PermissionRegistry::managerDefaults())->not->toContain(...$permissions)
        ->and(Role::query()->where('code', 'manager')->firstOrFail()->storedPermissions())->not->toContain(...$permissions)
        ->and(PermissionRegistry::isSensitive('settings.marketing.view'))->toBeTrue()
        ->and(PermissionRegistry::label('settings.marketing.update'))->toBe('Настройки: продвижение: изменение');
});

it('opens the page only with its rights (NF-73)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.seo.update']));
    expect(ManageMarketingSettings::canAccess())->toBeFalse();
    $this->get(ManageMarketingSettings::getUrl())->assertForbidden();

    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.view']));
    expect(ManageMarketingSettings::canAccess())->toBeTrue()
        ->and(Livewire::test(ManageMarketingSettings::class)->instance()->canEdit())->toBeFalse();
    $this->get(ManageMarketingSettings::getUrl())->assertOk()->assertSee('Продвижение');

    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.update']));
    expect(Livewire::test(ManageMarketingSettings::class)->instance()->canEdit())->toBeTrue();
});

it('shows only the live tabs and keeps the stored values of the others on save (FD-02, FD-15, FD-26, AN-01, AN-15)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $page = Livewire::test(ManageMarketingSettings::class);
    $fields = [
        FeedTab::class => 'feed_enabled',
        IndexNowTab::class => 'indexnow_enabled',
        SearchTab::class => 'llms_enabled',
        MetrikaTab::class => 'metrika_enabled',
        SourceTab::class => 'source_enabled',
    ];
    expect(array_keys($fields))->toBe(ManageMarketingSettings::TABS);

    foreach ($fields as $tab => $field) {
        $tab::isLive() ? $page->assertFormFieldIsVisible($field) : $page->assertFormFieldIsHidden($field);
    }

    $page->call('save')->assertHasNoFormErrors();

    app()->forgetInstance(MarketingSettings::class);
    $settings = app(MarketingSettings::class);
    expect($settings->llms_enabled)->toBeTrue()
        ->and($settings->source_enabled)->toBeTrue()
        ->and($settings->feed_enabled)->toBeFalse()
        ->and($settings->feed_interval_hours)->toBe(6);
});

it('is in the menu only when a tab is live (NF-73)', function (): void {
    $live = array_filter(ManageMarketingSettings::TABS, fn (string $tab): bool => $tab::isLive());

    expect(ManageMarketingSettings::shouldRegisterNavigation())->toBe($live !== []);
});

it('checks XMLWriter and the feed directories (NF-79)', function (): void {
    foreach (['ext_xmlwriter', 'feed_dir', 'feed_parts_dir'] as $key) {
        expect(stage25Check($key)->status)->toBe(CheckStatus::Ok);
    }

    config(['filesystems.disks.local.root' => __FILE__]);
    Storage::forgetDisk('local');

    expect(stage25Check('feed_dir')->status)->toBe(CheckStatus::Error);
});

it('has the IndexNow address in the config only (FD-15)', function (): void {
    expect(config('shop.indexnow_endpoint'))->toBe('https://yandex.com/indexnow');
});

it('declares the QR library in composer.json (NF-80, PM-28)', function (): void {
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require'])->toHaveKey('chillerlan/php-qrcode', '^5.0')
        ->and(class_exists(QRCode::class))->toBeTrue();
});
