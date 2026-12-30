<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\SegmentBuildStart;
use App\Enums\SegmentBuildState;
use App\Exceptions\SegmentException;
use App\Jobs\BuildSegment;
use App\Jobs\RecalculateCustomerStats;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Services\Marketing\MarketingFeatures;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds the members of segments (SG-05, SG-06): a new build is written next to the current one and becomes current in
 * one short transaction. Every start gets a new token, so an older chain of jobs stops as soon as a newer one begins.
 * The next build number is the same for all chains, so the rows of a running build are removed by its own chain only.
 */
final class SegmentBuilder
{
    /** Ids of customers per INSERT … SELECT. */
    public const RANGE = 1000;

    public const DELETE_CHUNK = 1000;

    public const STALE_MINUTES = 30;

    public function __construct(
        private readonly SegmentQuery $query,
        private readonly SegmentReferences $references,
        private readonly MarketingFeatures $features,
    ) {}

    public function start(CustomerSegment $segment): SegmentBuildStart
    {
        // Whatever runs now was started for other conditions or another moment.
        $this->release($segment->id);

        if (! $this->features->segments()) {
            return SegmentBuildStart::Disabled;
        }

        $this->references->forget();
        $conditions = $this->conditions($segment->fresh() ?? $segment);

        if ($conditions === null) {
            return SegmentBuildStart::Broken;
        }

        $token = (string) Str::uuid();
        DB::table('customer_segments')->where('id', $segment->id)->update([
            'build_state' => SegmentBuildState::Building->value,
            'build_token' => $token,
            'build_started_at' => now(),
        ]);

        // Read again: a job of this process may have written the time of the calculation just now.
        $settings = app(ReengagementSettings::class);
        $settings->refresh();

        if ($conditions->usesStats() && $settings->stats_calculated_at === null) {
            RecalculateCustomerStats::dispatch(true)->afterCommit();

            return SegmentBuildStart::WaitingForStats;
        }

        BuildSegment::dispatch($segment->id, $token)->afterCommit();

        return SegmentBuildStart::Started;
    }

    /**
     * Every active segment and every one that waits for the figures.
     */
    public function startAll(): int
    {
        $segments = CustomerSegment::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('build_state', SegmentBuildState::Building->value))
            ->orderBy('id')
            ->get();

        foreach ($segments as $segment) {
            $this->start($segment);
        }

        return $segments->count();
    }

    /**
     * Inserts ranges until the deadline.
     *
     * @return int|null the id to continue after, null when the build is finished or superseded
     */
    public function step(int $segmentId, string $token, int $afterId, float $deadline): ?int
    {
        if (! $this->features->segments()) {
            $this->release($segmentId, $token);

            return null;
        }

        // Rows of a build that never finished must not get into this one.
        if ($afterId === 0 && ! $this->purge($segmentId, $deadline, ownToken: $token)) {
            return 0;
        }

        $this->references->forget();

        do {
            // The id to continue after; `true` when this chain has ended its build, `false` when it lost the segment.
            $next = DB::transaction(function () use ($segmentId, $token, $afterId): int|bool {
                $segment = CustomerSegment::query()->whereKey($segmentId)->lockForUpdate()->first();

                if ($segment === null || $segment->build_state !== SegmentBuildState::Building
                    || DB::table('customer_segments')->where('id', $segmentId)->value('build_token') !== $token) {
                    return false;
                }

                $conditions = $this->conditions($segment);

                if ($conditions === null) {
                    $this->release($segmentId, $token, SegmentBuildState::Failed);

                    return true;
                }

                $target = $segment->build_no + 1;

                if ($afterId >= (int) Customer::query()->max('id')) {
                    $this->publish($segmentId, $target);

                    return true;
                }

                $select = $this->query->customers($conditions)
                    ->where('customers.id', '>', $afterId)
                    ->where('customers.id', '<=', $afterId + self::RANGE)
                    ->toBase()
                    ->select([])
                    ->selectRaw('?, customers.id, ?', [$segmentId, $target]);

                DB::table('customer_segment_members')->insertOrIgnoreUsing(['segment_id', 'customer_id', 'build_no'], $select);
                DB::table('customer_segments')->where('id', $segmentId)->update(['build_started_at' => now()]);

                return $afterId + self::RANGE;
                // INSERT … SELECT reads requests that staff may be changing: a deadlock is tried again.
            }, 3);

            // A superseded chain touches nothing: the rows next to the current build belong to the newer one.
            if (is_bool($next)) {
                if ($next) {
                    $this->purge($segmentId, $deadline);
                }

                return null;
            }

            $afterId = $next;
        } while (microtime(true) < $deadline);

        return $afterId;
    }

    public function fail(int $segmentId, string $token): void
    {
        $this->release($segmentId, $token, SegmentBuildState::Failed);
    }

    /**
     * SG-06: a build without progress for 30 minutes lost its worker.
     */
    public function markStale(): int
    {
        return DB::table('customer_segments')
            ->where('build_state', SegmentBuildState::Building->value)
            ->where('build_started_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['build_state' => SegmentBuildState::Failed->value, 'build_token' => null]);
    }

    /**
     * NF-117: rows left behind by former builds (`shop:cleanup`), also of a chain that died while segments are off —
     * the nightly command does not get as far as marking it then.
     *
     * @return int rows removed
     */
    public function purgeOldBuilds(float $deadline): int
    {
        $this->markStale();
        $removed = 0;
        $ids = DB::table('customer_segments')->where('build_state', '!=', SegmentBuildState::Building->value)->pluck('id');

        foreach ($ids as $id) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $this->purge((int) $id, $deadline, $removed);
        }

        return $removed;
    }

    /**
     * Deletes the rows of builds other than the current one, in chunks by primary key. Every chunk locks the segment and
     * reads its state again: while a build runs, the rows next to the current one are left alone, unless the caller is
     * that build (it clears what a dead chain left in its number).
     *
     * @return bool whether nothing the caller may remove is left
     */
    private function purge(int $segmentId, float $deadline, int &$removed = 0, ?string $ownToken = null): bool
    {
        do {
            $done = DB::transaction(function () use ($segmentId, $ownToken, &$removed): bool {
                $segment = DB::table('customer_segments')->where('id', $segmentId)->lockForUpdate()
                    ->first(['build_no', 'build_state', 'build_token']);

                if ($segment === null) {
                    return true;
                }

                $spare = $segment->build_state === SegmentBuildState::Building->value
                    && ($ownToken === null || $segment->build_token !== $ownToken);
                $members = DB::table('customer_segment_members')->where('segment_id', $segmentId);
                $old = (clone $members)->where('build_no', $spare ? '<' : '!=', (int) $segment->build_no)->value('build_no');

                if ($old === null) {
                    return true;
                }

                $ids = (clone $members)->where('build_no', $old)->limit(self::DELETE_CHUNK)->pluck('customer_id')->all();
                $removed += (clone $members)->where('build_no', $old)->whereIn('customer_id', $ids)->delete();

                return false;
            }, 3);

            if ($done) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    private function publish(int $segmentId, int $target): void
    {
        DB::table('customer_segments')->where('id', $segmentId)->update([
            'build_no' => $target,
            'members_count' => DB::table('customer_segment_members')->where('segment_id', $segmentId)->where('build_no', $target)->count(),
            'built_at' => now(),
            'build_state' => SegmentBuildState::Idle->value,
            'build_token' => null,
        ]);
    }

    private function release(int $segmentId, ?string $token = null, SegmentBuildState $state = SegmentBuildState::Idle): void
    {
        $query = DB::table('customer_segments')->where('id', $segmentId);

        if ($token !== null) {
            $query->where('build_token', $token);
        } else {
            $query->where('build_state', SegmentBuildState::Building->value);
        }

        $query->update(['build_state' => $state->value, 'build_token' => null]);
    }

    private function conditions(CustomerSegment $segment): ?SegmentConditions
    {
        try {
            $conditions = SegmentConditions::fromArray($segment->conditions);
        } catch (SegmentException) {
            return null;
        }

        return $this->references->broken($conditions) ? null : $conditions;
    }
}
