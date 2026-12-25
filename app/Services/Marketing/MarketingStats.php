<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * AC-10, TC-10: figures of one kind for the last days, counted from the outbox and the click counters of its system
 * links; cached for 10 minutes. No names and no cart contents.
 */
final class MarketingStats
{
    public const PERIODS = [7, 30, 90];

    public const CACHE_SECONDS = 600;

    /**
     * @return array{queued: int, sent: int, skipped: int, reasons: array<string, int>, clicks: int, unique_clicks: int, orders: int, revenue: int, codes: int, used_codes: int}
     */
    public function for(MarketingMessageKind $kind, int $days): array
    {
        return Cache::remember('marketing-stats:'.$kind->value.':'.$days, self::CACHE_SECONDS, fn (): array => $this->count($kind, $days));
    }

    /**
     * One line per period for the settings page.
     */
    public function summary(MarketingMessageKind $kind): string
    {
        $lines = [];

        foreach (self::PERIODS as $days) {
            $figures = $this->for($kind, $days);
            $reasons = [];

            foreach ($figures['reasons'] as $reason => $count) {
                $reasons[] = (MarketingSkipReason::tryFrom($reason)?->label() ?? $reason).': '.$count;
            }

            $replace = ['days' => $days, 'revenue' => Money::format($figures['revenue'])];

            foreach (['queued', 'sent', 'skipped', 'clicks', 'unique_clicks', 'orders', 'codes', 'used_codes'] as $name) {
                $replace[$name] = $figures[$name];
            }

            $lines[] = __('mail_templates.stats.line', $replace)
                .($reasons === [] ? '' : ' ('.implode(', ', $reasons).')');
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{queued: int, sent: int, skipped: int, reasons: array<string, int>, clicks: int, unique_clicks: int, orders: int, revenue: int, codes: int, used_codes: int}
     */
    private function count(MarketingMessageKind $kind, int $days): array
    {
        $from = now()->subDays($days);
        $rows = fn (): Builder => DB::table('marketing_messages')->where('kind', $kind->value)->where('created_at', '>=', $from);
        $statuses = $rows()->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status')->map(fn (mixed $n): int => (int) $n);
        $reasons = $rows()->where('status', MarketingMessageStatus::Skipped->value)->whereNotNull('skip_reason')
            ->groupBy('skip_reason')->selectRaw('skip_reason, COUNT(*) as n')->pluck('n', 'skip_reason')->map(fn (mixed $n): int => (int) $n)->all();
        // Both channels of one reason may lead to the same order: it is counted once.
        $orders = DB::table('orders')->whereIn('id', $rows()->whereNotNull('order_id')->select('order_id'))
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as revenue')->first();
        $codes = DB::table('promo_codes')->whereIn('id', $rows()->whereNotNull('promo_code_id')->select('promo_code_id'))
            ->whereNotNull('customer_id')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(CASE WHEN usage_count > 0 THEN 1 ELSE 0 END), 0) as used')->first();
        $clicks = DB::table('promo_link_stats')
            ->whereIn('promo_link_id', DB::table('promo_links')->select('id')->where('is_system', true)
                ->where('utm_campaign', $kind->value))
            ->where('day', '>=', $from->toDateString())
            ->selectRaw('COALESCE(SUM(clicks), 0) as clicks, COALESCE(SUM(unique_clicks), 0) as unique_clicks')->first();

        return [
            'queued' => (int) $statuses->sum(),
            'sent' => (int) ($statuses[MarketingMessageStatus::Sent->value] ?? 0),
            'skipped' => (int) ($statuses[MarketingMessageStatus::Skipped->value] ?? 0),
            'reasons' => $reasons,
            'clicks' => (int) ($clicks->clicks ?? 0),
            'unique_clicks' => (int) ($clicks->unique_clicks ?? 0),
            'orders' => (int) ($orders->n ?? 0),
            'revenue' => Money::fromRubles((string) ($orders->revenue ?? 0)),
            'codes' => (int) ($codes->n ?? 0),
            'used_codes' => (int) ($codes->used ?? 0),
        ];
    }
}
