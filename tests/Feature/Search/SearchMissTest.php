<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\SearchMiss;
use App\Models\SearchSynonym;
use App\Services\Search\SearchMissRecorder;
use App\Services\Themes\ThemePreview;
use App\Support\AtomicRateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

function missSearch(string $term, array $params = [], string $ip = '203.0.113.5'): void
{
    test()->call('GET', route('search', ['q' => $term] + $params), server: ['REMOTE_ADDR' => $ip])->assertOk();
}

/** @return array<string, int> */
function misses(): array
{
    return SearchMiss::query()->pluck('hits', 'query')->map(fn ($hits): int => (int) $hits)->all();
}

it('stores an aggregate of an empty search and nothing about the visitor (SR-05, NF-69)', function (): void {
    missSearch('  Несуществующий   ТОВАР ');

    expect(misses())->toBe(['несуществующий товар' => 1])
        ->and(Schema::getColumnListing('search_misses'))->toEqualCanonicalizing(['id', 'query', 'hits', 'last_seen_at', 'created_at'])
        ->and(json_encode(DB::table('search_misses')->get()))->not->toContain('203.0.113');
});

it('counts a query once a day per client network (SR-05)', function (): void {
    missSearch('пылесос');
    missSearch('ПЫЛЕСОС');
    missSearch('пылесос', ip: '198.51.100.7');

    expect(misses())->toBe(['пылесос' => 2]);

    $this->travel(25)->hours();
    missSearch('пылесос');

    expect(misses())->toBe(['пылесос' => 3]);
});

it('adds at most a fixed number of new queries per network, and keeps counting the listed ones (SR-05)', function (): void {
    foreach (range(1, SearchMissRecorder::NEW_QUERIES_PER_NETWORK) as $i) {
        missSearch("случайный {$i}");
    }

    missSearch('сверх предела');

    expect(SearchMiss::query()->count())->toBe(SearchMissRecorder::NEW_QUERIES_PER_NETWORK)
        // Nothing is left in the cache for a skipped query either.
        ->and(RateLimiter::attempts('search-miss:'.sha1(sha1('203.0.113.5').'|сверх предела')))->toBe(0);

    // Another network is not affected, and its row is then counted for the capped network too.
    missSearch('чужой запрос', ip: '198.51.100.7');
    missSearch('чужой запрос');
    missSearch('чужой запрос');
    expect(misses()['чужой запрос'])->toBe(2);

    $this->travel(25)->hours();
    missSearch('сверх предела');
    expect(misses()['сверх предела'])->toBe(1);
});

it('skips the miss at once when the counter lock is busy (SR-05)', function (): void {
    $key = 'search-miss:'.sha1(sha1('203.0.113.5').'|занятый замок');
    $lock = Cache::lock('rate-limit:'.sha1($key), 30);
    expect($lock->get())->toBeTrue();

    $started = microtime(true);
    missSearch('занятый замок');

    expect(microtime(true) - $started)->toBeLessThan(AtomicRateLimiter::WAIT_SECONDS)
        ->and(misses())->toBe([]);
    $lock->release();
});

it('skips short, long, e-mail and phone-like queries (SR-05)', function (): void {
    foreach (['аб', str_repeat('а', 65), 'ivan@example.com', '+7 (999) 123-45-67', 'заказ 1234567'] as $term) {
        missSearch($term);
    }

    expect(misses())->toBe([]);

    missSearch('модель 123456');
    missSearch(str_repeat('б', 64));

    expect(misses())->toHaveCount(2);
});

it('records only the first page without filters, and nothing from suggestions (SR-05)', function (): void {
    missSearch('комбайн', ['page' => 2]);
    missSearch('комбайн', ['price_from' => '100']);
    missSearch('комбайн', ['in_stock' => 1]);
    missSearch('комбайн', ['exact' => 1]);
    $this->getJson(route('search.suggest', ['q' => 'комбайн']))->assertOk();

    expect(misses())->toBe([]);
});

it('does not record a query that synonyms or the other layout answer (SR-05)', function (): void {
    SearchSynonym::factory()->create(['words' => ['толстовка', 'худи']]);
    Product::factory()->create(['name' => 'Толстовка']);
    Product::factory()->create(['name' => 'Кроссовки']);

    missSearch('худи');
    missSearch('rhjccjdrb');

    expect(misses())->toBe([]);

    missSearch('ljvcnjr');
    expect(misses())->toBe(['ljvcnjr' => 1]);
});

it('records nothing in the «view as group» and theme preview modes (SR-05)', function (): void {
    previewAs($this, guestGroup());
    missSearch('тайный запрос');
    expect(misses())->toBe([]);

    $this->flushSession();
    $this->actingAs(staffWith([ThemePreview::PERMISSION]));
    $this->withSession([ThemePreview::SESSION_KEY => ['theme_id' => 'volt', 'overrides' => []]]);
    missSearch('другой запрос');
    expect(misses())->toBe([]);
});

it('never fails the page when the write fails (SR-05)', function (): void {
    SearchMiss::creating(function (): void {
        throw new RuntimeException('disk full');
    });

    missSearch('что угодно');

    expect(misses())->toBe([]);
    SearchMiss::flushEventListeners();
});

it('increments instead of failing when a parallel request inserted the query first (SR-05)', function (): void {
    SearchMiss::creating(function (SearchMiss $miss): void {
        DB::table('search_misses')->insert(['query' => $miss->query, 'hits' => 1, 'last_seen_at' => now()]);
    });

    missSearch('гонка запросов');
    SearchMiss::flushEventListeners();

    expect(misses())->toBe(['гонка запросов' => 2]);
});

it('counts spellings the database collation treats as equal in one row (SR-05)', function (): void {
    // utf8mb4_unicode_ci ignores accents («é» equals «e»; case and «ё» are normalized before); SQLite does not. Neither may fail.
    missSearch('crème brûlée');
    missSearch('creme brulee');

    expect(array_sum(misses()))->toBe(2)
        ->and(SearchMiss::query()->count())->toBe(DB::getDriverName() === 'mysql' ? 1 : 2);
});

it('adds at most 4 queries to an empty search (SR-05, NF-67)', function (): void {
    $count = function (string $term): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        missSearch($term);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $count('прогрев@example.com');

    // An «@» query is neither recorded nor finds anything; «ghjgecr» tries the other layout and is recorded.
    $base = $count('a@b');
    $full = $count('ghjgecr');

    expect(SearchMiss::query()->count())->toBe(1)
        ->and($full - $base)->toBeLessThanOrEqual(4)
        ->and($full)->toBeLessThanOrEqual(30);
});

it('removes rows not seen for 90 days and keeps the most frequent 2000 (SR-05)', function (): void {
    SearchMiss::factory()->create(['query' => 'старый', 'hits' => 100, 'last_seen_at' => now()->subDays(91)]);
    SearchMiss::factory()->create(['query' => 'свежий', 'hits' => 100, 'last_seen_at' => now()->subDays(89)]);
    DB::table('search_misses')->insert(array_map(
        fn (int $i): array => ['query' => "редкий {$i}", 'hits' => 2, 'last_seen_at' => now()],
        range(1, SearchMissRecorder::MAX_ROWS),
    ));
    SearchMiss::factory()->create(['query' => 'единичный', 'hits' => 1]);

    $this->artisan('shop:cleanup')->expectsOutput(__('cleanup.search_misses', ['count' => 3]))->assertSuccessful();

    expect(SearchMiss::query()->count())->toBe(SearchMissRecorder::MAX_ROWS)
        ->and(SearchMiss::query()->whereIn('query', ['старый', 'единичный'])->count())->toBe(0)
        ->and(SearchMiss::query()->where('query', 'свежий')->count())->toBe(1);
});
