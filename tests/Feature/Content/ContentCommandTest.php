<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';

use App\Jobs\GenerateSitemap;
use App\Models\BlogRubric;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\IndexNowUrl;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\CollectionCounts;
use App\Services\Content\ContentRunner;
use App\Settings\MarketingSettings;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-24 12:00:00');
    config(['app.url' => 'https://shop.test', 'shop.sitemap_rebuild_on_change' => true]);
});

afterEach(function (): void {
    @unlink(app(ContentRunner::class)->runPath());
});

function contentIndexNow(): void
{
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => '0123456789abcdef0123456789abcdef']);
}

/** @return list<string> */
function contentQueued(): array
{
    return IndexNowUrl::query()->where('is_queued', true)->orderBy('path')->pluck('path')->all();
}

/** Runs the command and returns how many times it moved the catalog version on. */
function contentRun(): int
{
    $bumps = 0;
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$bumps): void {
        $bumps += $event->key === CatalogVersion::KEY ? 1 : 0;
    });
    test()->artisan('shop:content')->assertSuccessful();
    Event::forget(KeyWritten::class);

    return $bumps;
}

it('does nothing and reads no table of the stage while both features are off (NF-99)', function (): void {
    article(['slug' => 'a', 'published_at' => now()->addHour()]);
    Carbon::setTestNow(now()->addHours(2));
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $version = CatalogVersion::current();

    contentRun();

    expect(preg_grep('/blog_posts|blog_rubrics|collections/', $queries))->toBe([])
        ->and(CatalogVersion::current())->toBe($version)
        ->and(app(ContentRunner::class)->lastRun())->toBeNull();
});

it('brings a scheduled article to /blog, RSS and the home block in one run, once (BL-03, review of PR #85)', function (): void {
    enableBlog();
    contentIndexNow();
    storeHomeBlocks([homeBlock('posts', ['title' => 'Статьи', 'count' => 3])]);
    $rubric = BlogRubric::factory()->create(['slug' => 'sovety']);
    article(['slug' => 'staraya', 'title' => 'Старая статья'])->forceFill(['announced_at' => now()->subDay()])->save();
    article(['slug' => 'novaya', 'title' => 'Новая статья', 'rubric_id' => $rubric->id, 'published_at' => now()->addMinutes(5)]);
    IndexNowUrl::query()->delete();

    // Warm the caches before the time comes.
    $this->get('/blog')->assertOk()->assertDontSee('Новая статья');
    $this->get('/blog/rss.xml')->assertOk()->assertDontSee('Новая статья');
    $this->get('/')->assertOk()->assertDontSee('Новая статья');

    Carbon::setTestNow(now()->addMinutes(9));
    Queue::fake();

    expect(contentRun())->toBe(1)
        ->and(contentQueued())->toBe(['/blog', '/blog/novaya', '/blog/rubric/sovety']);
    Queue::assertPushed(GenerateSitemap::class, 1);
    $this->get('/blog')->assertSee('Новая статья');
    $this->get('/blog/rss.xml')->assertSee('Новая статья');
    $this->get('/')->assertSee('Новая статья');

    IndexNowUrl::query()->delete();

    expect(contentRun())->toBe(0)->and(contentQueued())->toBe([]);
    Queue::assertPushed(GenerateSitemap::class, 1);
    expect(app(ContentRunner::class)->lastRun()?->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('announces both boundaries of a collection period, once each (CL-09, CL-21, review of PR #86)', function (): void {
    colEnable();
    contentIndexNow();
    $collection = colRules(['new_days' => 30], ['slug' => 'leto', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(3)]);
    $inactive = colRules(['new_days' => 30], ['is_active' => false, 'starts_at' => now()->addHour()]);
    expect($collection->refresh()->period_announced)->toBe('pending');
    IndexNowUrl::query()->delete();
    Queue::fake();

    $run = function (int $hours): array {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00')->addHours($hours));
        IndexNowUrl::query()->delete();

        return [contentRun(), contentQueued()];
    };

    expect($run(0))->toBe([0, []])
        ->and($run(2))->toBe([1, ['/collections/leto']])
        ->and($collection->refresh()->period_announced)->toBe('current')
        ->and($inactive->refresh()->period_announced)->toBe('current')
        ->and($run(2))->toBe([0, []])
        ->and($run(4))->toBe([1, ['/collections/leto']])
        ->and($collection->refresh()->period_announced)->toBe('ended')
        ->and($run(4))->toBe([0, []]);
    Queue::assertPushed(GenerateSitemap::class, 2);
});

it('warms the numbers of the visible collections for every group (D-272)', function (): void {
    colEnable();
    $open = colRules(['new_days' => 30]);
    $off = colRules(['new_days' => 30], ['is_active' => false]);
    CatalogVersion::bump();

    contentRun();

    $counts = app(CollectionCounts::class);

    foreach (CustomerGroup::query()->get() as $group) {
        $access = app(CatalogAccess::class)->for($group);
        expect(Cache::get($counts->key($open->id, $access)))->not->toBeNull()
            ->and(Cache::get($counts->key($off->id, $access)))->toBeNull();
    }
});

it('leaves the tables of a switched-off feature alone (NF-99)', function (): void {
    enableBlog();
    Collection::factory()->active()->create(['starts_at' => now()->subDay()]);
    Collection::query()->toBase()->update(['period_announced' => null]);

    contentRun();

    expect(Collection::query()->value('period_announced'))->toBeNull();
});

it('asks for no sitemap when only a collection hidden from guests crosses a boundary', function (): void {
    colEnable();
    colRules(['new_days' => 30], ['visible_group_ids' => [CustomerGroup::retail()->id], 'starts_at' => now()->addHour()]);
    Carbon::setTestNow(now()->addHours(2));
    Queue::fake();

    // The version still moves: the group of the collection sees a change.
    expect(contentRun())->toBe(1);
    Queue::assertNotPushed(GenerateSitemap::class);
});
