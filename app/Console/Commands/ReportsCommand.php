<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AssignOrderManagers;
use App\Jobs\RecalculateReportDays;
use App\Models\ReportDay;
use App\Services\Reports\ReportDirtyDays;
use Illuminate\Console\Command;

/**
 * RP-07, RP-08, NF-83: queues the recalculation of the sales aggregates. Does nothing while the reports are off.
 */
class ReportsCommand extends Command
{
    protected $signature = 'shop:reports
        {--refresh= : Only mark the last N days for recalculation}
        {--rebuild : Mark every day and queue a full recalculation}
        {--assign-managers : Fill empty responsible managers from the status history}';

    protected $description = 'Recalculate the daily sales aggregates (RP-07)';

    public function handle(ReportDirtyDays $days): int
    {
        if (! $days->enabled()) {
            $this->line(__('reports.command.disabled'));

            return self::SUCCESS;
        }

        if ($this->option('assign-managers')) {
            AssignOrderManagers::dispatch();
            $this->line(__('reports.command.assign_queued'));

            return self::SUCCESS;
        }

        if ($this->option('rebuild')) {
            $days->rebuild();
            $this->line(__('reports.command.rebuild_queued'));

            return self::SUCCESS;
        }

        if ($this->option('refresh') !== null) {
            $days->markRecent((int) $this->option('refresh'));
            $this->line(__('reports.command.marked'));

            return self::SUCCESS;
        }

        if (ReportDay::query()->whereNotNull('dirty_at')->exists()) {
            RecalculateReportDays::dispatch();
            $this->line(__('reports.command.queued'));
        } else {
            $this->line(__('reports.command.clean'));
        }

        return self::SUCCESS;
    }
}
