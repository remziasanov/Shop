<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Reports\ReportDirtyDays;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * RP-12, only on request: requests without a responsible staff member get the one of their earliest history entry that
 * has a staff member. Set values stay. Batches of 500; the last one starts the full rebuild of the reports.
 */
class AssignOrderManagers implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 500;

    public const BUDGET_SECONDS = 25.0;

    public int $tries = 1;

    public int $timeout = 40;

    public int $uniqueFor = 600;

    public function __construct(public int $afterId = 0, public float $budget = self::BUDGET_SECONDS) {}

    public function handle(ReportDirtyDays $days): void
    {
        $started = microtime(true);
        $after = $this->afterId;

        do {
            $ids = DB::table('orders')->where('id', '>', $after)->whereNull('manager_id')->orderBy('id')->limit(self::BATCH)->pluck('id');

            if ($ids->isEmpty()) {
                if ($days->enabled()) {
                    $days->rebuild();
                }

                return;
            }

            $first = DB::table('order_status_history')
                ->whereIn('order_id', $ids->all())
                ->whereNotNull('user_id')
                ->groupBy('order_id')
                ->selectRaw('min(id) as id')
                ->pluck('id');

            $byUser = [];

            foreach (DB::table('order_status_history')->whereIn('id', $first->all())->get(['order_id', 'user_id']) as $entry) {
                $byUser[(int) $entry->user_id][] = (int) $entry->order_id;
            }

            foreach ($byUser as $user => $orders) {
                // API-06: a change of a request moves updated_at (the API and the exchange follow it).
                DB::table('orders')->whereIn('id', $orders)->whereNull('manager_id')->update(['manager_id' => $user, 'updated_at' => now()]);
            }

            $after = (int) $ids->last();
        } while (microtime(true) - $started < $this->budget);

        self::dispatch($after, $this->budget);
    }
}
