<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\ReengagementState;
use App\Services\Segments\CustomerStatsCalculator;
use App\Services\Segments\SegmentBuilder;
use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * SG-04, SG-06: recalculates the figures of all customers (`$full`) or of those whose requests changed since the last
 * finished run, in batches of 500 for up to 25 s; then queues its continuation or starts the builds of the segments.
 */
class RecalculateCustomerStats implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const STEP_SECONDS = 25;

    /** Minutes repeated before the last run: a request saved by a transaction that committed late is not lost. */
    public const OVERLAP_MINUTES = 10;

    public int $tries = 1;

    public int $timeout = 40;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly bool $full = false,
        public readonly ?string $startedAt = null,
        public readonly int $afterId = 0,
    ) {}

    public function uniqueId(): string
    {
        return $this->full ? 'full' : 'changed';
    }

    public function handle(CustomerStatsCalculator $calculator, MarketingFeatures $features): void
    {
        if (! $features->statsNeeded()) {
            return;
        }

        $settings = app(ReengagementSettings::class);
        $settings->refresh();
        $last = $settings->stats_calculated_at;
        $full = $this->full || $last === null;
        $startedAt = $this->startedAt ?? now()->toDateTimeString();
        $since = $full ? '' : CarbonImmutable::parse($last)->subMinutes(self::OVERLAP_MINUTES)->toDateTimeString();
        $deadline = microtime(true) + self::STEP_SECONDS;
        $afterId = $this->afterId;

        while (true) {
            $ids = $full ? $calculator->allIds($afterId) : $calculator->changedIds($since, $afterId);

            if ($ids === []) {
                break;
            }

            $calculator->calculate($ids);
            $afterId = (int) end($ids);

            if (microtime(true) >= $deadline) {
                self::dispatch($full, $startedAt, $afterId);

                return;
            }
        }

        app(ReengagementState::class)->write(['stats_calculated_at' => $startedAt]);

        if ($features->segments()) {
            app(SegmentBuilder::class)->startAll();
        }
    }
}
