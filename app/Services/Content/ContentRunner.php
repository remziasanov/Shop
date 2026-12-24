<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Services\Access\CatalogAccess;
use App\Services\Blog\BlogCache;
use App\Services\Blog\BlogPublisher;
use App\Services\Collections\CollectionCounts;
use App\Services\Collections\Collections;
use App\Services\Seo\IndexNowEvents;
use App\Services\Seo\SitemapRebuild;
use App\Services\System\Heartbeat;
use App\Settings\ContentSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * The periodic work of the blog and the collections (`shop:content`, NF-99, D-263): announce the scheduled articles
 * whose time has come and the collections that crossed a period boundary (one catalog version bump, IndexNow, sitemap),
 * then warm the numbers of the collections. Idempotent; nothing happens while both features are off.
 *
 * Nothing is needed for the «за последние N дней» condition: lists are computed on request and the cached numbers
 * expire within an hour.
 */
final class ContentRunner
{
    /** At most this many articles and collections are announced per run. */
    public const BATCH = 200;

    /** Collections counted per query while warming: the deadline is checked between these chunks. */
    public const WARM_CHUNK = 25;

    /** Time budget of a run in seconds; the warm-up stops at it. */
    public const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly ContentSettings $settings,
        private readonly BlogPublisher $publisher,
        private readonly BlogCache $cache,
        private readonly Collections $collections,
        private readonly CollectionCounts $counts,
        private readonly CatalogAccess $catalog,
        private readonly IndexNowEvents $indexNow,
        private readonly Heartbeat $heartbeat,
    ) {}

    /**
     * @return array{enabled: bool, articles: int, collections: int, warmed: int}
     */
    public function run(): array
    {
        $summary = ['enabled' => false, 'articles' => 0, 'collections' => 0, 'warmed' => 0];

        if (! $this->settings->blog_enabled && ! $this->settings->collections_enabled) {
            return $summary;
        }

        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $summary['enabled'] = true;

        $listedToGuests = 0;

        // One transaction, one version bump after it (BL-12).
        $this->cache->batch(function () use (&$summary, &$listedToGuests): void {
            if ($this->settings->blog_enabled) {
                foreach ($this->publisher->announceDue(self::BATCH) as $post) {
                    $this->indexNow->blogPostPublished($post);
                    $summary['articles']++;
                }
            }

            if ($this->settings->collections_enabled) {
                [$summary['collections'], $listedToGuests] = $this->announcePeriods();
            }
        });

        // The sitemap is what guests see: a boundary of a collection hidden from them changes nothing in it.
        if ($summary['articles'] + $listedToGuests > 0) {
            SitemapRebuild::request();
        }

        $summary['warmed'] = $this->warmCounts($deadline);
        $this->recordRun();

        return $summary;
    }

    /** The time of the last run with a feature on, for `shop:doctor`. */
    public function lastRun(): ?CarbonImmutable
    {
        if (! is_file($this->runPath())) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim((string) file_get_contents($this->runPath())));
        } catch (Throwable) {
            return null;
        }
    }

    public function runPath(): string
    {
        return $this->heartbeat->path().'.content';
    }

    private function recordRun(): void
    {
        $path = $this->runPath();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, CarbonImmutable::now()->toIso8601String(), LOCK_EX);
    }

    /**
     * Numbers of the collections each group can open, computed ahead of the visitors (D-272): the guest first. Only the
     * missing numbers cost a query, one per {@see WARM_CHUNK} collections.
     *
     * @return int collections covered for the guest
     */
    private function warmCounts(float $deadline): int
    {
        if (! $this->settings->collections_enabled) {
            return 0;
        }

        $covered = 0;
        $guest = $this->catalog->guestGroup();
        $groups = CustomerGroup::query()->orderBy('id')->get()->sortBy(fn (CustomerGroup $group): int => $group->code === $guest->code ? 0 : 1);

        foreach ($groups as $group) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $access = $this->catalog->for($group);
            $now = now();

            Collection::query()->select(Collections::COLUMNS)->where('is_active', true)
                ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
                ->chunkById(self::WARM_CHUNK, function ($chunk) use ($access, $group, $guest, $deadline, &$covered): bool {
                    $visible = $chunk->filter(fn (Collection $collection): bool => $this->collections->isAvailable($collection, $access));
                    $this->counts->for($visible, $access);

                    if ($group->code === $guest->code) {
                        $covered += $visible->count();
                    }

                    return microtime(true) < $deadline;
                });
        }

        return $covered;
    }

    /**
     * CL-09: collections whose state differs from the announced one.
     *
     * @return array{int, int} active collections announced, and those of them guests may see inside their period
     */
    private function announcePeriods(): array
    {
        $changed = [];

        Collection::query()
            ->where(fn (Builder $query) => $query->whereNotNull('starts_at')->orWhereNotNull('ends_at'))
            ->chunkById(self::BATCH, function ($chunk) use (&$changed): bool {
                foreach ($chunk as $collection) {
                    if ($collection->periodState() !== $collection->period_announced && count($changed) < self::BATCH) {
                        $changed[] = $collection;
                    }
                }

                return count($changed) < self::BATCH;
            });

        $announced = 0;
        $listedToGuests = 0;

        foreach ($changed as $collection) {
            // Only the mark: `updated_at` (the sitemap lastmod) stays and no model event fires.
            Collection::query()->whereKey($collection->id)->toBase()->update(['period_announced' => $collection->periodState()]);

            if ($collection->is_active) {
                $this->indexNow->collectionPeriodCrossed($collection);
                $announced++;
                $inPeriod = $collection->replicate()->forceFill(['starts_at' => null, 'ends_at' => null]);
                $listedToGuests += $this->collections->isAvailable($inPeriod, $this->catalog->guest()) ? 1 : 0;
            }
        }

        if ($announced > 0) {
            $this->cache->changed();
        }

        return [$announced, $listedToGuests];
    }
}
