<?php

declare(strict_types=1);

use App\Enums\CategoryAccessMode;
use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use App\Enums\ImportStatus;
use App\Enums\SalesMode;
use App\Events\ImportFinished;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\FeedWarningWidget;
use App\Jobs\BuildYmlFeed;
use App\Models\Category;
use App\Models\FeedBuild;
use App\Models\Import;
use App\Models\Product;
use App\Models\User;
use App\Services\Feeds\YmlFeedBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    config(['app.url' => 'https://shop.test']);
});

it('builds the same file in a chain of several jobs as in one step (FD-08, FD-13)', function (): void {
    feedSettings();
    $category = Category::factory()->create();
    foreach (range(1, 7) as $i) {
        feedProduct('Товар '.$i, [], $category);
    }
    $this->travelTo(now()->startOfSecond());

    $whole = (string) builtFeed()?->asXML();
    $small = app(YmlFeedBuilder::class)->withChunk(2);
    $build = $small->start(FeedBuildTrigger::Manual);
    $cursor = 0;
    $steps = 0;
    while ($cursor !== null) {
        $cursor = $small->step($build->run, $cursor, microtime(true) - 1);
        $steps++;
    }
    $small->finish($build->run);

    expect($steps)->toBe(4)
        ->and((string) publishedFeed()?->asXML())->toBe($whole);
});

it('hands over to the next job with the cursor and ends with the publishing job (FD-08)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    Queue::fake();

    $build = app(YmlFeedBuilder::class)->request(FeedBuildTrigger::Manual);
    Queue::assertPushed(BuildYmlFeed::class, fn (BuildYmlFeed $job): bool => $job->run === $build->run && $job->cursor === 0 && $job->tries === 1 && $job->timeout === 40);

    app()->call([new BuildYmlFeed($build->run, 0), 'handle']);
    Queue::assertPushed(BuildYmlFeed::class, fn (BuildYmlFeed $job): bool => $job->cursor === YmlFeedBuilder::PUBLISH);
    app()->call([new BuildYmlFeed($build->run, YmlFeedBuilder::PUBLISH), 'handle']);

    expect(publishedFeed())->not->toBeNull()->and($build->refresh()->status)->toBe(FeedBuildStatus::Completed);
});

it('leaves the published file when a step fails (FD-09)', function (): void {
    feedSettings();
    $product = feedProduct('Лампа');
    builtFeed();
    $before = Storage::disk('local')->get(YmlFeedBuilder::PATH);
    $product->update(['name' => 'Другая']);
    Queue::fake();
    $build = app(YmlFeedBuilder::class)->request(FeedBuildTrigger::Manual);
    // The offers part is replaced by a directory: the step cannot write to it.
    Storage::disk('local')->delete('feeds/tmp/'.$build->run.'.part');
    Storage::disk('local')->makeDirectory('feeds/tmp/'.$build->run.'.part');

    app()->call([new BuildYmlFeed($build->run, 0), 'handle']);

    expect($build->refresh()->status)->toBe(FeedBuildStatus::Failed)
        ->and($build->error)->not->toBeNull()
        ->and(Storage::disk('local')->get(YmlFeedBuilder::PATH))->toBe($before);
    Queue::assertPushed(BuildYmlFeed::class, 1);
});

it('refuses to publish a broken file and keeps the old one (FD-08)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    builtFeed();
    $before = Storage::disk('local')->get(YmlFeedBuilder::PATH);

    $builder = app(YmlFeedBuilder::class);
    $build = $builder->start(FeedBuildTrigger::Manual);
    $builder->step($build->run, 0);
    Storage::disk('local')->append('feeds/tmp/'.$build->run.'.part', '<offer>');

    try {
        $builder->finish($build->run);
    } catch (Throwable $e) {
        $builder->fail($build->run, $e);
    }

    expect($build->refresh()->status)->toBe(FeedBuildStatus::Failed)
        ->and($build->error)->toContain('not valid XML')
        ->and(Storage::disk('local')->get(YmlFeedBuilder::PATH))->toBe($before)
        ->and(Storage::disk('local')->files('feeds'))->toBe([YmlFeedBuilder::PATH]);
});

it('cuts a long error to the column (FD-09)', function (): void {
    $build = FeedBuild::factory()->create(['error' => str_repeat('я', 400)]);

    expect(mb_strlen((string) $build->refresh()->error))->toBe(255);
});

it('runs one build at a time and replaces a dead one (FD-09)', function (): void {
    feedSettings();
    $builder = app(YmlFeedBuilder::class);
    $first = $builder->start(FeedBuildTrigger::Schedule);

    expect($first)->not->toBeNull()->and($builder->start(FeedBuildTrigger::Manual))->toBeNull();

    $this->travel(29)->minutes();
    expect($builder->start(FeedBuildTrigger::Manual))->toBeNull();

    $this->travel(2)->minutes();
    $second = $builder->start(FeedBuildTrigger::Manual);

    expect($second)->not->toBeNull()
        ->and($first->refresh()->status)->toBe(FeedBuildStatus::Failed)
        ->and(Storage::disk('local')->exists('feeds/tmp/'.$first->run.'.part'))->toBeFalse();
});

it('keeps the last 30 builds (FD-09)', function (): void {
    feedSettings();
    FeedBuild::factory()->count(35)->create();

    app(YmlFeedBuilder::class)->buildNow();

    expect(FeedBuild::query()->count())->toBe(30);
});

it('queues a build when the period has passed, by force at once (FD-10)', function (): void {
    feedSettings(['feed_interval_hours' => 6]);
    feedProduct('Лампа');
    Queue::fake();

    $this->artisan('shop:feed')->assertSuccessful();
    Queue::assertPushed(BuildYmlFeed::class, 1);
    FeedBuild::query()->update(['status' => FeedBuildStatus::Completed, 'started_at' => now()->subHours(5)]);
    $this->artisan('shop:feed')->assertSuccessful();
    Queue::assertPushed(BuildYmlFeed::class, 1);

    $this->artisan('shop:feed --force')->assertSuccessful();
    Queue::assertPushed(BuildYmlFeed::class, 2);
    FeedBuild::query()->update(['status' => FeedBuildStatus::Completed, 'started_at' => now()->subHours(6)->addMinutes(3)]);
    $this->artisan('shop:feed')->assertSuccessful();
    Queue::assertPushed(BuildYmlFeed::class, 3);
});

it('does nothing while the feed is off (FD-10)', function (): void {
    Queue::fake();

    $this->artisan('shop:feed --force')->assertSuccessful();

    expect(FeedBuild::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('rebuilds after a successful import, not after a failed one (FD-10)', function (ImportStatus $status, int $pushed): void {
    feedSettings();
    Queue::fake();

    event(new ImportFinished(Import::factory()->create(['status' => $status])));

    Queue::assertPushed(BuildYmlFeed::class, $pushed);
})->with([
    'completed' => [ImportStatus::Completed, 1],
    'with errors' => [ImportStatus::CompletedWithErrors, 1],
    'failed' => [ImportStatus::Failed, 0],
]);

it('holds a request back while an import runs and serves it afterwards (FD-10)', function (): void {
    feedSettings();
    Queue::fake();
    $import = Import::factory()->create(['status' => ImportStatus::Processing, 'last_activity_at' => now()]);

    expect(app(YmlFeedBuilder::class)->request(FeedBuildTrigger::Manual))->toBeNull();
    Queue::assertNothingPushed();

    $import->update(['status' => ImportStatus::Failed]);
    event(new ImportFinished($import));
    Queue::assertPushed(BuildYmlFeed::class, 1);
});

it('starts the build asked for while one was running, after it (FD-10)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    Queue::fake();
    $builder = app(YmlFeedBuilder::class);
    $build = $builder->request(FeedBuildTrigger::Schedule);
    expect($builder->request(FeedBuildTrigger::Settings))->toBeNull();

    app()->call([new BuildYmlFeed($build->run, 0), 'handle']);
    app()->call([new BuildYmlFeed($build->run, YmlFeedBuilder::PUBLISH), 'handle']);

    expect(FeedBuild::query()->count())->toBe(2)
        ->and(FeedBuild::query()->latest('id')->firstOrFail()->trigger)->toBe(FeedBuildTrigger::Settings);
});

it('rebuilds when the guest access changes (NF-74)', function (): void {
    feedSettings();
    $category = Category::factory()->create();
    feedProduct('Лампа', [], $category);
    Queue::fake();

    configureGuest([], CategoryAccessMode::AllExcept, [$category]);
    Queue::assertPushed(BuildYmlFeed::class);

    FeedBuild::query()->delete();
    Queue::fake();
    $category->update(['is_active' => false]);
    Queue::assertPushed(BuildYmlFeed::class, 1);

    FeedBuild::query()->delete();
    Queue::fake();
    $category->update(['name' => 'Переименована']);
    Product::query()->firstOrFail()->forceFill(['base_price' => '1.00', 'stock_qty' => 1])->save();
    Queue::assertNothingPushed();
});

it('serves the published file without a session, with cache headers and 304 (FD-11)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    $this->get('/feeds/yml.xml')->assertNotFound();
    builtFeed();

    $response = $this->get('/feeds/yml.xml')->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/xml; charset=UTF-8')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=600')->toContain('public')
        ->and($response->headers->get('Last-Modified'))->not->toBeNull()
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBe([]);

    $this->get('/feeds/yml.xml', ['If-Modified-Since' => $response->headers->get('Last-Modified')])->assertStatus(304);

    feedSettings(['feed_enabled' => false]);
    $this->get('/feeds/yml.xml')->assertNotFound();
});

it('limits the feed to 60 requests a minute (FD-11)', function (): void {
    Cache::flush();
    foreach (range(1, 60) as $i) {
        $this->get('/feeds/yml.xml')->assertNotFound();
    }

    $this->get('/feeds/yml.xml')->assertStatus(429);
});

it('warns on the dashboard after two failed builds in a row (FD-12)', function (): void {
    feedSettings();
    $this->actingAs(User::factory()->admin()->create());
    FeedBuild::factory()->create(['status' => FeedBuildStatus::Failed]);
    expect(FeedWarningWidget::canView())->toBeFalse();

    FeedBuild::factory()->create(['status' => FeedBuildStatus::Failed]);
    expect(FeedWarningWidget::canView())->toBeTrue()
        ->and(Livewire::test(Dashboard::class)->instance()->getWidgets())->toContain(FeedWarningWidget::class);

    FeedBuild::factory()->create();
    expect(FeedWarningWidget::canView())->toBeFalse();
});

it('builds a few thousand products in bounded steps (NF-76)', function (): void {
    feedSettings();
    $category = Category::factory()->create();
    $template = Product::factory()->inCategory($category)->make(['base_price' => '100.00', 'sales_mode' => SalesMode::Both])->getAttributes();
    $rows = [];
    foreach (range(1, 3000) as $i) {
        $rows[] = array_merge($template, [
            'sku' => 'BULK-'.$i, 'name' => 'Товар '.$i, 'slug' => 'bulk-'.$i, 'search_text' => 'bulk', 'final_price' => '100.00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('products')->insert($chunk);
    }

    $builder = app(YmlFeedBuilder::class);
    $build = $builder->start(FeedBuildTrigger::Manual);
    $started = microtime(true);
    $cursor = 0;
    $steps = 0;
    while ($cursor !== null) {
        // No time left: every job reads one chunk of 200.
        $cursor = $builder->step($build->run, $cursor, microtime(true));
        $steps++;
    }
    $builder->finish($build->run);

    expect($steps)->toBeGreaterThanOrEqual(15)
        ->and($build->refresh()->offers_count)->toBe(3000)
        ->and(count(publishedFeed()->shop->offers->offer))->toBe(3000)
        ->and(microtime(true) - $started)->toBeLessThan(20.0);
});

it('serves a request held back during a build that failed, once (FD-09, FD-10)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    Queue::fake();
    $builder = app(YmlFeedBuilder::class);
    $build = $builder->request(FeedBuildTrigger::Schedule);
    expect($builder->request(FeedBuildTrigger::Settings))->toBeNull();
    Storage::disk('local')->delete('feeds/tmp/'.$build->run.'.part');
    Storage::disk('local')->makeDirectory('feeds/tmp/'.$build->run.'.part');

    app()->call([new BuildYmlFeed($build->run, 0), 'handle']);

    $next = FeedBuild::query()->latest('id')->firstOrFail();
    expect($build->refresh()->status)->toBe(FeedBuildStatus::Failed)
        ->and($next->status)->toBe(FeedBuildStatus::Running)
        ->and($next->trigger)->toBe(FeedBuildTrigger::Settings)
        ->and($builder->pullPending())->toBeNull();
    Queue::assertPushed(BuildYmlFeed::class, fn (BuildYmlFeed $job): bool => $job->run === $next->run && $job->cursor === 0);

    // A second failure has nothing held back: no third build.
    Storage::disk('local')->delete('feeds/tmp/'.$next->run.'.part');
    Storage::disk('local')->makeDirectory('feeds/tmp/'.$next->run.'.part');
    app()->call([new BuildYmlFeed($next->run, 0), 'handle']);
    expect(FeedBuild::query()->count())->toBe(2);
});

it('serves the held-back request when the worker kills a job (FD-09)', function (): void {
    feedSettings();
    Queue::fake();
    $builder = app(YmlFeedBuilder::class);
    $build = $builder->request(FeedBuildTrigger::Schedule);
    $builder->request(FeedBuildTrigger::Manual);

    (new BuildYmlFeed($build->run, 0))->failed(new RuntimeException('timeout'));

    expect($build->refresh()->status)->toBe(FeedBuildStatus::Failed)
        ->and(FeedBuild::query()->latest('id')->firstOrFail()->trigger)->toBe(FeedBuildTrigger::Manual);
});

it('writes the same offers when the time budget splits the build into several jobs (FD-08, NF-76)', function (): void {
    feedSettings();
    $category = Category::factory()->create();
    foreach (range(1, 9) as $i) {
        feedProduct('Товар '.$i, [], $category);
    }
    $this->travelTo(now()->startOfSecond());
    builtFeed();
    $whole = Storage::disk('local')->get(YmlFeedBuilder::PATH);
    Storage::disk('local')->delete(YmlFeedBuilder::PATH);
    Queue::fake();
    $small = app(YmlFeedBuilder::class)->withChunk(2);
    $build = $small->request(FeedBuildTrigger::Manual);
    $cursor = 0;
    $jobs = 0;

    while ($cursor !== null) {
        // The deadline has passed already: every job reads one chunk and hands over.
        $cursor = $small->step($build->run, $cursor, microtime(true) - 1);
        $jobs++;
    }
    $small->finish($build->run);

    expect($jobs)->toBeGreaterThanOrEqual(2)
        ->and($build->refresh()->offers_count)->toBe(9)
        ->and(Storage::disk('local')->get(YmlFeedBuilder::PATH))->toBe($whole);
});
