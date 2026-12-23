<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\IndexNowUrl;
use App\Settings\MarketingSettings;
use Illuminate\Support\Facades\DB;

/**
 * The queue of addresses waiting for IndexNow (FD-17, D-229). Paths only, one row per path; a sent row is kept for the
 * daily limit and queued again when its page changes.
 */
final class IndexNowQueue
{
    /** At most this many rows wait; the nightly sitemap covers the rest. */
    public const MAX_PENDING = 20_000;

    private const MAX_PATH = 500;

    public function enabled(): bool
    {
        return app(MarketingSettings::class)->indexnow_enabled;
    }

    /**
     * Queue the paths once the current transaction has committed.
     *
     * @param  list<string>  $paths
     */
    public function add(array $paths): void
    {
        $paths = array_values(array_unique(array_filter(
            $paths,
            fn (string $path): bool => $path !== '' && mb_strlen($path) <= self::MAX_PATH,
        )));

        if ($paths === [] || ! $this->enabled()) {
            return;
        }

        DB::afterCommit(fn () => $this->write($paths));
    }

    public function pending(): int
    {
        return IndexNowUrl::query()->where('is_queued', true)->count();
    }

    /**
     * @param  list<string>  $paths
     */
    private function write(array $paths): void
    {
        foreach (array_chunk($paths, 500) as $chunk) {
            $rows = [];

            foreach ($chunk as $path) {
                $rows[IndexNowUrl::hashPath($path)] = $path;
            }

            $existing = IndexNowUrl::query()->whereIn('path_hash', array_keys($rows))->get(['id', 'path_hash', 'is_queued']);
            $requeue = $existing->reject(fn (IndexNowUrl $url): bool => $url->is_queued)->modelKeys();
            $new = array_values(array_diff_key($rows, array_flip($existing->pluck('path_hash')->all())));

            $room = max(0, self::MAX_PENDING - $this->pending());
            $requeue = array_slice($requeue, 0, $room);
            $new = array_slice($new, 0, max(0, $room - count($requeue)));

            if ($requeue !== []) {
                // `sent_at` stays: it counts towards the limit of its day.
                IndexNowUrl::query()->whereKey($requeue)->update(['is_queued' => true, 'attempts' => 0, 'created_at' => now()]);
            }

            if ($new !== []) {
                IndexNowUrl::query()->insertOrIgnore(array_map(IndexNowUrl::rowFor(...), $new));
            }
        }
    }
}
