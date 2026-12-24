<?php

declare(strict_types=1);

use App\Enums\CategoryAccessMode;
use App\Enums\ImportStatus;
use App\Events\ImportFinished;
use App\Jobs\QueueIndexNowAfterImport;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Import;
use App\Models\IndexNowUrl;
use App\Models\Page;
use App\Models\Product;
use App\Services\Catalog\CatalogVersion;
use App\Services\Sales\CartAvailability;
use App\Services\Seo\IndexNowClient;
use App\Services\Seo\IndexNowKey;
use App\Services\Seo\IndexNowQueue;
use App\Settings\MarketingSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\LaravelSettings\Events\SettingsLoaded;
use Spatie\LaravelSettings\Events\SettingsSaved;

const INDEXNOW_KEY = '0123456789abcdef0123456789abcdef';

beforeEach(function (): void {
    config(['app.url' => 'https://shop.test']);
    Http::preventStrayRequests();
});

function indexNowOn(array $values = []): void
{
    setSettings(MarketingSettings::class, array_merge(['indexnow_enabled' => true, 'indexnow_key' => INDEXNOW_KEY], $values));
}

function inProduction(): void
{
    app()->detectEnvironment(fn (): string => 'production');
}

/**
 * @return list<string>
 */
function queuedPaths(): array
{
    return IndexNowUrl::query()->where('is_queued', true)->orderBy('path')->pluck('path')->all();
}

/** A product made before IndexNow is switched on (nothing is queued for it). */
function quietProduct(array $attributes = [], ?Category $category = null): Product
{
    return groupProduct($category ?? Category::factory()->create(), 'Лампа', $attributes);
}

it('queues a new active product and each content change of a visible one (FD-17)', function (string $field, mixed $value): void {
    $product = quietProduct(['slug' => 'lamp']);
    indexNowOn();

    $product->update([$field => $value]);

    expect(queuedPaths())->toContain('/product/lamp');
})->with([
    ['name', 'Новая'], ['short_description', 'Кратко'], ['description', 'Полное'], ['meta_title', 'T'], ['meta_description', 'D'],
]);

it('queues a created active product only (FD-17)', function (): void {
    indexNowOn();
    $category = Category::factory()->create();
    Product::factory()->inCategory($category)->create(['slug' => 'seen']);
    Product::factory()->inCategory($category)->inactive()->create(['slug' => 'unseen']);

    expect(queuedPaths())->toContain('/product/seen')->not->toContain('/product/unseen');
});

it('queues both addresses of a changed slug, never for price or stock (FD-17)', function (): void {
    $product = quietProduct(['slug' => 'old']);
    indexNowOn();

    $product->forceFill(['base_price' => '5.00', 'stock_qty' => 1, 'sort_order' => 5])->save();
    expect(queuedPaths())->toBe([]);

    $product->slug = 'new';
    $product->save();
    expect(queuedPaths())->toBe(['/product/new', '/product/old']);
});

it('queues what the guest saw before or sees after, never what it never saw (FD-18)', function (): void {
    $hidden = Category::factory()->create(['slug' => 'hidden']);
    $open = Category::factory()->create(['slug' => 'open']);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);
    $secret = quietProduct(['slug' => 'secret'], $hidden);
    $visible = quietProduct(['slug' => 'visible'], $open);
    $off = quietProduct(['slug' => 'off', 'is_active' => false], $open);
    $moved = quietProduct(['slug' => 'moved'], $open);
    indexNowOn();

    $secret->update(['name' => 'x']);
    $off->update(['name' => 'y']);
    expect(queuedPaths())->toBe([]);

    $visible->update(['is_active' => false]);
    $moved->update(['category_id' => $hidden->id]);
    expect(queuedPaths())->toBe(['/product/moved', '/product/visible']);
});

it('queues deleted and restored products (FD-17)', function (): void {
    $product = quietProduct(['slug' => 'gone']);
    indexNowOn();

    $product->delete();
    expect(queuedPaths())->toBe(['/product/gone']);

    IndexNowUrl::query()->delete();
    $product->restore();
    expect(queuedPaths())->toBe(['/product/gone']);

    $product->delete();
    IndexNowUrl::query()->delete();
    $product->forceDelete();
    expect(queuedPaths())->toBe([]);
});

it('queues category pages on their fields and on deletion (FD-17)', function (): void {
    $category = Category::factory()->create(['slug' => 'lamps']);
    indexNowOn();

    $category->update(['sort_order' => 3]);
    expect(queuedPaths())->toBe([]);

    $category->update(['name' => 'Светильники']);
    expect(queuedPaths())->toBe(['/catalog/lamps']);

    IndexNowUrl::query()->delete();
    $category->update(['is_active' => false]);
    expect(queuedPaths())->toBe(['/catalog/lamps']);

    // Hidden before and after.
    IndexNowUrl::query()->delete();
    $category->update(['name' => 'Ещё']);
    expect(queuedPaths())->toBe([]);

    $category->update(['is_active' => true]);
    IndexNowUrl::query()->delete();
    $category->delete();
    expect(queuedPaths())->toBe(['/catalog/lamps']);
});

it('does not queue a category hidden from the guest (FD-18)', function (): void {
    $category = Category::factory()->create(['slug' => 'secret']);
    configureGuest([], CategoryAccessMode::AllExcept, [$category]);
    indexNowOn();

    $category->update(['name' => 'x', 'description' => 'y']);

    expect(queuedPaths())->toBe([]);
});

it('queues static pages on their fields, only when the guest sees them (FD-17)', function (): void {
    $page = Page::factory()->create(['slug' => 'about', 'is_active' => true, 'visible_group_ids' => null]);
    $private = Page::factory()->create(['slug' => 'partners', 'is_active' => true, 'visible_group_ids' => [CustomerGroup::retail()->id]]);
    indexNowOn();

    $page->update(['content' => '<p>новое</p>']);
    $private->update(['title' => 'x']);
    expect(queuedPaths())->toBe(['/page/about']);

    IndexNowUrl::query()->delete();
    $page->update(['visible_group_ids' => [CustomerGroup::retail()->id]]);
    expect(queuedPaths())->toBe(['/page/about']);
});

it('keeps one row per path and queues a sent one again (FD-17)', function (): void {
    indexNowOn();
    $queue = app(IndexNowQueue::class);
    $queue->add(['/a', '/a', '/b']);
    $queue->add(['/a']);
    expect(IndexNowUrl::query()->count())->toBe(2);

    IndexNowUrl::query()->where('path', '/a')->update(['is_queued' => false, 'sent_at' => now(), 'attempts' => 3, 'created_at' => now()->subDay()]);
    $queue->add(['/a']);
    $row = IndexNowUrl::query()->where('path', '/a')->sole();

    expect($row->is_queued)->toBeTrue()
        ->and($row->attempts)->toBe(0)
        ->and($row->sent_at)->not->toBeNull()
        ->and($row->created_at->isToday())->toBeTrue();
});

it('does not queue while the feature is off or over the limit (FD-17)', function (): void {
    app(IndexNowQueue::class)->add(['/a']);
    expect(IndexNowUrl::query()->count())->toBe(0);

    indexNowOn();
    $rows = [];
    foreach (range(1, IndexNowQueue::MAX_PENDING - 1) as $i) {
        $rows[] = IndexNowUrl::rowFor('/p/'.$i);
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        IndexNowUrl::query()->insert($chunk);
    }

    app(IndexNowQueue::class)->add(['/x', '/y', '/'.str_repeat('z', 600)]);

    expect(app(IndexNowQueue::class)->pending())->toBe(IndexNowQueue::MAX_PENDING);
});

it('collects imported products once after the import, not during it (FD-19)', function (): void {
    $category = Category::factory()->create();
    quietProduct(['slug' => 'old-one', 'updated_at' => now()->subDay()], $category);
    Product::query()->update(['updated_at' => now()->subDay()]);
    indexNowOn();
    $import = Import::factory()->create(['status' => ImportStatus::Processing, 'started_at' => now()->subMinute(), 'last_activity_at' => now()]);
    Product::factory()->inCategory($category)->create(['slug' => 'during']);
    quietProduct(['slug' => 'off', 'is_active' => false], $category);
    expect(queuedPaths())->toBe([]);

    $import->update(['status' => ImportStatus::Completed]);
    Queue::fake();
    event(new ImportFinished($import));
    Queue::assertPushed(QueueIndexNowAfterImport::class, 1);

    app()->call([new QueueIndexNowAfterImport($import->id), 'handle']);
    expect(queuedPaths())->toBe(['/product/during']);
});

it('sends one batch of at most 500 addresses with the key file location (FD-20, FD-22)', function (): void {
    indexNowOn();
    inProduction();
    foreach (range(1, 501) as $i) {
        IndexNowUrl::factory()->create(['path' => '/p/'.$i, 'created_at' => now()->subHour()->addSeconds($i)]);
    }
    Http::fake(['*' => Http::response('', 202)]);

    $this->artisan('shop:indexnow')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(function (ClientRequest $request): bool {
        return $request->url() === 'https://yandex.com/indexnow' && $request->method() === 'POST'
            && $request['host'] === 'shop.test' && $request['key'] === INDEXNOW_KEY
            && $request['keyLocation'] === 'https://shop.test/'.INDEXNOW_KEY.'.txt'
            && count($request['urlList']) === 500 && $request['urlList'][0] === 'https://shop.test/p/1';
    });
    expect(app(IndexNowClient::class)->sentToday())->toBe(500)
        ->and(app(IndexNowQueue::class)->pending())->toBe(1)
        ->and(app(MarketingSettings::class)->indexnow_last_response_code)->toBe(202)
        ->and(app(MarketingSettings::class)->indexnow_last_response_at)->not->toBeNull();
});

it('keeps to 10 000 addresses a day (FD-20)', function (): void {
    indexNowOn();
    inProduction();
    $rows = [];
    foreach (range(1, IndexNowClient::DAILY_LIMIT - 1) as $i) {
        $rows[] = ['path' => '/s/'.$i, 'path_hash' => sha1('/s/'.$i), 'attempts' => 0, 'is_queued' => false, 'sent_at' => now(), 'created_at' => now()];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        IndexNowUrl::query()->insert($chunk);
    }
    IndexNowUrl::factory()->count(3)->create();
    Http::fake(['*' => Http::response()]);

    $this->artisan('shop:indexnow')->assertSuccessful();
    Http::assertSent(fn (ClientRequest $request): bool => count($request['urlList']) === 1);

    $this->artisan('shop:indexnow')->assertSuccessful();
    Http::assertSentCount(1);
});

it('retries after 429, 5xx and a timeout and drops after five attempts (FD-20)', function (int $status): void {
    indexNowOn();
    inProduction();
    IndexNowUrl::factory()->create(['path' => '/a']);
    Http::fake(['*' => Http::response('', $status)]);

    $this->artisan('shop:indexnow')->assertSuccessful();
    expect(IndexNowUrl::query()->sole()->attempts)->toBe(1)
        ->and(app(IndexNowClient::class)->pausedUntil())->toBeNull();

    foreach (range(1, 4) as $i) {
        $this->artisan('shop:indexnow');
    }
    expect(IndexNowUrl::query()->count())->toBe(0);
})->with([429, 500, 503, 301]);

it('treats a connection failure as a retry without a code (FD-20)', function (): void {
    indexNowOn();
    inProduction();
    IndexNowUrl::factory()->create();
    Http::fake(fn () => throw new ConnectionException('timeout'));

    $this->artisan('shop:indexnow')->assertSuccessful();

    expect(IndexNowUrl::query()->sole()->attempts)->toBe(1)
        ->and(app(MarketingSettings::class)->indexnow_last_response_code)->toBeNull();
});

it('pauses for a day when the service rejects, surviving a cache clear (FD-20)', function (int $status): void {
    indexNowOn();
    inProduction();
    IndexNowUrl::factory()->create();
    Http::fake(['*' => Http::response('', $status)]);

    $this->artisan('shop:indexnow')->assertSuccessful();
    Cache::flush();
    $this->artisan('shop:indexnow')->assertSuccessful();

    Http::assertSentCount(1);
    expect(app(IndexNowClient::class)->pausedUntil())->not->toBeNull()
        ->and(IndexNowUrl::query()->sole()->attempts)->toBe(0)
        ->and(app(MarketingSettings::class)->indexnow_last_response_code)->toBe($status);

    $this->travel(25)->hours();
    $this->artisan('shop:indexnow')->assertSuccessful();
    Http::assertSentCount(2);
})->with([400, 403, 422]);

it('sends nothing outside production, while off or closed (FD-20)', function (): void {
    IndexNowUrl::factory()->create();
    Http::fake();
    indexNowOn();
    $this->artisan('shop:indexnow')->assertSuccessful();

    inProduction();
    indexNowOn(['indexnow_enabled' => false]);
    $this->artisan('shop:indexnow')->assertSuccessful();
    indexNowOn();
    generalSettings(['shop_open' => false]);
    $this->artisan('shop:indexnow')->assertSuccessful();

    Http::assertNothingSent();
    expect(IndexNowUrl::query()->where('is_queued', true)->count())->toBe(1);
});

it('sets connect and answer timeouts and follows no redirect (FD-20)', function (): void {
    indexNowOn();
    inProduction();
    IndexNowUrl::factory()->create();
    $options = [];
    Http::fake(function (ClientRequest $request, array $used) use (&$options) {
        $options = $used;

        return Http::response();
    });

    $this->artisan('shop:indexnow')->assertSuccessful();

    expect($options['connect_timeout'])->toBe(5)
        ->and($options['timeout'])->toBe(10)
        ->and($options['allow_redirects'])->toBeFalse();
});

it('serves the key file for its own key only, also while the shop is closed (FD-16)', function (): void {
    $this->get('/'.INDEXNOW_KEY.'.txt')->assertNotFound();
    indexNowOn();

    $response = $this->get('/'.INDEXNOW_KEY.'.txt')->assertOk();
    expect($response->getContent())->toBe(INDEXNOW_KEY)
        ->and($response->headers->get('Content-Type'))->toContain('text/plain')
        ->and($response->headers->getCookies())->toBe([]);
    $this->get('/'.str_repeat('a', 32).'.txt')->assertNotFound();
    $this->get('/robots.txt')->assertOk()->assertSee('User-agent');

    generalSettings(['shop_open' => false]);
    $this->get('/'.INDEXNOW_KEY.'.txt')->assertOk();

    indexNowOn(['indexnow_enabled' => false]);
    $this->get('/'.INDEXNOW_KEY.'.txt')->assertNotFound();
});

it('limits the key file to 30 requests a minute (FD-16)', function (): void {
    Cache::flush();
    indexNowOn();
    foreach (range(1, 30) as $i) {
        $this->get('/'.INDEXNOW_KEY.'.txt')->assertOk();
    }

    $this->get('/'.INDEXNOW_KEY.'.txt')->assertStatus(429);
});

it('creates a 32 hex key, keeps it, and a new one lifts the pause (FD-15)', function (): void {
    $keys = app(IndexNowKey::class);
    $first = $keys->ensure();

    expect($first)->toMatch('/^[a-f0-9]{32}$/')->and($keys->ensure())->toBe($first);

    setSettings(MarketingSettings::class, ['indexnow_paused_until' => now()->addDay()->toIso8601String()]);
    expect($keys->regenerate())->not->toBe($first)
        ->and(app(IndexNowClient::class)->pausedUntil())->toBeNull();
});

it('stores the answer without flushing the menu or cart caches (FD-20)', function (): void {
    indexNowOn();
    inProduction();
    IndexNowUrl::factory()->create();
    Http::fake(['*' => Http::response('', 403)]);
    Cache::put(CartAvailability::CACHE_KEY, true, 600);
    $version = CatalogVersion::current();
    Event::fake([SettingsSaved::class]);

    $this->artisan('shop:indexnow')->assertSuccessful();

    Event::assertNotDispatched(SettingsSaved::class);
    CatalogVersion::reset();
    expect(CatalogVersion::current())->toBe($version)
        ->and(Cache::has(CartAvailability::CACHE_KEY))->toBeTrue();

    // A fresh instance (another request, the settings cache) sees the stored state.
    app()->forgetInstance(MarketingSettings::class);
    expect(app(MarketingSettings::class)->indexnow_last_response_code)->toBe(403)
        ->and(app(IndexNowClient::class)->pausedUntil())->not->toBeNull()
        ->and(app(MarketingSettings::class)->indexnow_key)->toBe(INDEXNOW_KEY);
});

it('leaves no stale settings copy when an admin saves while the answer is stored (FD-20)', function (): void {
    config(['settings.cache.enabled' => true]);
    indexNowOn();
    inProduction();
    IndexNowUrl::factory()->create();
    Http::fake(['*' => Http::response('', 200)]);
    $saved = false;
    // The save lands right after the sender has read the settings back.
    Event::listen(SettingsLoaded::class, function (SettingsLoaded $event) use (&$saved): void {
        if (! $saved && $event->settings instanceof MarketingSettings && $event->settings->indexnow_last_response_code === 200) {
            $saved = true;
            $event->settings->getRepository()->updatePropertiesPayload('marketing', ['llms_intro' => 'Saved by the admin']);
        }
    });

    $this->artisan('shop:indexnow')->assertSuccessful();
    app()->forgetInstance(MarketingSettings::class);

    expect($saved)->toBeTrue()
        ->and(app(MarketingSettings::class)->llms_intro)->toBe('Saved by the admin')
        ->and(app(MarketingSettings::class)->indexnow_last_response_code)->toBe(200);
});
