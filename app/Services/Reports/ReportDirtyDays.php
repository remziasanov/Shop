<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\StockDocumentStatus;
use App\Jobs\RecalculateReportDays;
use App\Models\Order;
use App\Models\ReportDay;
use App\Settings\OrderDeskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * RP-07, RP-08: which days of the sales aggregates wait to be recalculated. Days are «Y-m-d» in the application
 * time zone, the zone the timestamps are stored in (RP-03).
 */
final class ReportDirtyDays
{
    private const CHUNK = 500;

    public function enabled(): bool
    {
        return app(OrderDeskSettings::class)->reports_enabled;
    }

    /**
     * Mark the day the request was created on and, once returns have been used, the days its posted returns belong to
     * (RT-16): one write, plus one read of the stored returns mark per request or job (`ReturnsUsedMark`) and, after the
     * first return, one read of the return days.
     */
    public function markOrder(Order $order): void
    {
        $zone = (string) config('app.timezone');
        $days = [];

        if ($order->created_at !== null) {
            $days[$order->created_at->copy()->setTimezone($zone)->format('Y-m-d')] = true;
        }

        if (app(ReturnsUsedMark::class)->used()) {
            $posted = DB::table('order_returns')->where('order_id', $order->getKey())
                ->where('status', StockDocumentStatus::Posted->value)->pluck('posted_at');

            foreach ($posted as $moment) {
                $days[substr((string) $moment, 0, 10)] = true;
            }
        }

        if ($days !== []) {
            $now = now();
            ReportDay::query()->upsert(
                array_map(fn (string $day): array => ['day' => $day, 'dirty_at' => $now], array_keys($days)),
                ['day'],
                ['dirty_at'],
            );
        }
    }

    public function mark(string $day): void
    {
        ReportDay::query()->upsert([['day' => $day, 'dirty_at' => now()]], ['day'], ['dirty_at']);
    }

    /**
     * RP-08 «Обновить»: the day is tried at once, also when it is backing off after failures.
     */
    public function refresh(string $day): void
    {
        ReportDay::query()->upsert(
            [['day' => $day, 'dirty_at' => now(), 'failed_attempts' => 0, 'retry_after' => null]],
            ['day'],
            ['dirty_at', 'failed_attempts', 'retry_after'],
        );
    }

    /**
     * RP-07: the nightly safety net, the last `$days` days including today.
     */
    public function markRecent(int $days): void
    {
        $today = CarbonImmutable::now()->startOfDay();
        $now = now();
        $rows = [];

        for ($i = max(1, $days) - 1; $i >= 0; $i--) {
            $rows[] = ['day' => $today->subDays($i)->format('Y-m-d'), 'dirty_at' => $now];
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            ReportDay::query()->upsert($chunk, ['day'], ['dirty_at']);
        }
    }

    /**
     * RP-08: every day from the first request until today is to be calculated again, then the job starts.
     */
    public function rebuild(): void
    {
        $this->markAll();
        RecalculateReportDays::dispatch();
    }

    public function markAll(): void
    {
        $today = CarbonImmutable::now()->startOfDay();
        $first = DB::table('orders')->min('created_at');
        $from = $first === null ? $today : CarbonImmutable::parse((string) $first)->startOfDay();
        $from = $from->min($today);
        $now = now();

        // Rows left over from requests that no longer exist at all.
        foreach (['report_days', 'report_daily_sales', 'report_daily_products'] as $table) {
            DB::table($table)->where('day', '<', $from->format('Y-m-d'))->delete();
        }

        $rows = [];

        for ($day = $from; $day <= $today; $day = $day->addDay()) {
            $rows[] = ['day' => $day->format('Y-m-d'), 'dirty_at' => $now, 'computed_at' => null, 'failed_attempts' => 0, 'retry_after' => null];

            if (count($rows) === self::CHUNK) {
                ReportDay::query()->upsert($rows, ['day'], ['dirty_at', 'computed_at', 'failed_attempts', 'retry_after']);
                $rows = [];
            }
        }

        if ($rows !== []) {
            ReportDay::query()->upsert($rows, ['day'], ['dirty_at', 'computed_at', 'failed_attempts', 'retry_after']);
        }

        // RP-03: from now on the aggregates are calculated in the current zone.
        $settings = app(OrderDeskSettings::class);
        $settings->refresh();
        $settings->reports_timezone = (string) config('app.timezone');
        $settings->save();
    }
}
