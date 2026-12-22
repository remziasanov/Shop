<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Enums\AuditAction;
use App\Models\SearchMiss;
use App\Services\Access\ViewerContext;
use App\Services\Themes\ActiveTheme;
use App\Services\Users\AuditLogger;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

use function Illuminate\Support\defer;

/**
 * «Искали — не нашли» (SR-05): an aggregate of queries that found nothing. It stores the query, a counter and a date;
 * no customer, group, IP address or session.
 */
final class SearchMissRecorder
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 64;

    /** A query with this many digits or more may be a phone number and is not stored. */
    public const DIGITS_LIMIT = 7;

    /** One query from one client network counts once in this window, seconds. */
    public const WINDOW_SECONDS = 86400;

    /** New rows one client network may add in {@see WINDOW_SECONDS}, so that random queries cannot flood the report. */
    public const NEW_QUERIES_PER_NETWORK = 50;

    public const RETENTION_DAYS = 90;

    public const MAX_ROWS = 2000;

    public function __construct(
        private readonly SearchNormalizer $normalizer,
        private readonly ViewerContext $viewer,
        private readonly ActiveTheme $theme,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Counts a miss after the response is flushed (after it is finished only where PHP can finish a request early, as
     * under FPM). The write waits for no lock. Never fails the page.
     */
    public function record(string $term): void
    {
        try {
            $query = $this->normalizer->normalize($term);

            // Staff looking at the shop (theme preview, «view as group») are not visitors.
            if (! $this->isRecordable($query) || $this->viewer->isPreview() || $this->theme->isPreview()) {
                return;
            }

            $ip = request()->ip();

            defer(fn () => $this->write($query, $ip));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function isRecordable(string $query): bool
    {
        $length = mb_strlen($query);

        return $length >= self::MIN_LENGTH
            && $length <= self::MAX_LENGTH
            && ! str_contains($query, '@')
            && preg_match_all('/\p{Nd}/u', $query) < self::DIGITS_LIMIT;
    }

    /**
     * «Очистить всё» (SR-06): empties the report and writes the journal. The caller checks the permission.
     */
    public function clear(): int
    {
        $rows = (int) SearchMiss::query()->delete();
        $this->audit->record(AuditAction::SearchMissesCleared, null, null, ['rows' => $rows]);

        return $rows;
    }

    /**
     * Retention: rows not seen for 90 days go, then the rarest ones above the row limit.
     */
    public function purge(float $deadline): int
    {
        $deleted = (int) SearchMiss::query()->where('last_seen_at', '<', now()->subDays(self::RETENTION_DAYS))->delete();

        while (microtime(true) < $deadline) {
            $excess = SearchMiss::query()->count() - self::MAX_ROWS;

            if ($excess <= 0) {
                break;
            }

            $ids = SearchMiss::query()->orderBy('hits')->orderBy('last_seen_at')->orderBy('id')
                ->limit(min($excess, 500))->pluck('id')->all();
            $deleted += (int) SearchMiss::query()->whereIn('id', $ids)->delete();
        }

        return $deleted;
    }

    private function write(string $query, ?string $ip): void
    {
        try {
            $network = sha1(ClientIpKey::of($ip));
            $newKey = 'search-miss-new:'.$network;

            // A network over its cap still counts the queries already listed, and leaves nothing behind for the others.
            if (RateLimiter::tooManyAttempts($newKey, self::NEW_QUERIES_PER_NETWORK)
                && ! SearchMiss::query()->where('query', $query)->exists()) {
                return;
            }

            // No waiting for the lock (a busy one means «skip»): without fastcgi_finish_request() the visitor waits too.
            if (AtomicRateLimiter::hit('search-miss:'.sha1($network.'|'.$query), self::WINDOW_SECONDS, 0) > 1) {
                return;
            }

            // Update first: the column collation of MySQL may treat another spelling («é»/«e») as the same query.
            if ($this->increment($query) > 0
                || AtomicRateLimiter::hit($newKey, self::WINDOW_SECONDS, 0) > self::NEW_QUERIES_PER_NETWORK) {
                return;
            }

            try {
                SearchMiss::query()->create(['query' => $query, 'hits' => 1, 'last_seen_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                // A parallel request inserted it between the two statements.
                $this->increment($query);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function increment(string $query): int
    {
        return SearchMiss::query()->where('query', $query)->update([
            'hits' => DB::raw('hits + 1'),
            'last_seen_at' => now(),
        ]);
    }
}
