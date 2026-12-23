<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ReportDay;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Reports\SalesReportBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * RP-07, NF-83: recalculates the dirty days, newest first, for up to 25 s, then queues its continuation. One job waits
 * in the queue at most (unique until it starts, so the running one can queue the next) and a cache lock keeps two runs
 * from overlapping. A day that fails stays dirty, is skipped by the rest of the chain and is retried by the schedule.
 */
class RecalculateReportDays implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Below the 25 s of RP-07, so that queueing the continuation still fits. */
    public const BUDGET_SECONDS = 24.0;

    private const LOCK = 'reports:recalculate';

    public int $tries = 1;

    public int $timeout = 40;

    public int $uniqueFor = 600;

    /**
     * @param  list<string>  $skip  days that failed earlier in this chain
     */
    public function __construct(public float $budget = self::BUDGET_SECONDS, public array $skip = []) {}

    public function handle(SalesReportBuilder $builder, ReportDirtyDays $days): void
    {
        if (! $days->enabled()) {
            return;
        }

        $lock = Cache::lock(self::LOCK, 60);

        if (! $lock->get()) {
            return;
        }

        $skip = $this->skip;

        try {
            $started = microtime(true);
            $longest = 0.0;

            while (($day = $this->next($skip)) !== null) {
                // The first day is always done; another one only when the longest so far still fits the budget.
                if ($longest > 0.0 && microtime(true) - $started + $longest >= $this->budget) {
                    break;
                }

                $from = microtime(true);

                try {
                    $builder->recalculate($day);
                } catch (Throwable $e) {
                    report($e);
                    $skip[] = $day;
                }

                $longest = max($longest, microtime(true) - $from, 0.001);
            }
        } finally {
            $lock->release();
        }

        if ($this->next($skip) !== null) {
            self::dispatch($this->budget, $skip);
        }
    }

    /**
     * @param  list<string>  $skip
     */
    private function next(array $skip): ?string
    {
        return ReportDay::query()
            ->whereNotNull('dirty_at')
            ->when($skip !== [], fn (Builder $query) => $query->whereNotIn('day', $skip))
            ->orderByDesc('day')
            ->first()?->day;
    }
}
