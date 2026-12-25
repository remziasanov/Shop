<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingMessageStatus;
use App\Models\Mailing;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The figures of a mailing card (ML-21). Those counted from the outbox are cached for a minute and kept on the mailing
 * when the log is about to be pruned (ML-11); clicks and orders by link come from the daily counters and the orders.
 * Money is in kopecks. There is no open rate: «sent» means accepted by the mail server.
 *
 * @phpstan-type Journal array{total: int, statuses: array<string, int>, reasons: array<string, int>, unsubscribed: int, orders_after: int, orders_after_sum: int, codes_used: int, final?: bool}
 */
final class MailingFigures
{
    private const CACHE_SECONDS = 60;

    /**
     * @return array{total: int, statuses: array<string, int>, reasons: array<string, int>, unsubscribed: int, orders_after: int, orders_after_sum: int, codes_used: int, clicks: int, unique_clicks: int, orders_link: int, orders_link_sum: int}
     */
    public function for(Mailing $mailing): array
    {
        $journal = ($mailing->totals['final'] ?? false) === true
            ? $mailing->totals
            : Cache::remember(self::cacheKey($mailing), self::CACHE_SECONDS, fn (): array => $this->journal($mailing));

        return $journal + $this->live($mailing);
    }

    public static function cacheKey(Mailing $mailing): string
    {
        return 'mailing-figures:'.$mailing->id.':'.$mailing->version;
    }

    /**
     * @return Journal
     */
    public function journal(Mailing $mailing): array
    {
        $rows = fn (): Builder => DB::table('marketing_messages')->where('mailing_id', $mailing->id);
        $statuses = $reasons = [];

        foreach ($rows()->groupBy('status', 'skip_reason')->selectRaw('status, skip_reason, COUNT(*) as n')->get() as $row) {
            $statuses[$row->status] = ($statuses[$row->status] ?? 0) + (int) $row->n;

            if ($row->status === MarketingMessageStatus::Skipped->value && $row->skip_reason !== null) {
                $reasons[$row->skip_reason] = (int) $row->n;
            }
        }

        $unsubscribed = DB::table('marketing_consents')->where('action', MarketingConsentAction::Revoked->value)
            ->whereIn('marketing_message_id', $rows()->select('id'))->distinct()->count('customer_id');
        $after = $this->orders(DB::table('orders')->whereIn('id', $rows()->whereNotNull('order_id')->select('order_id')));

        return [
            'total' => (int) array_sum($statuses),
            'statuses' => $statuses,
            'reasons' => $reasons,
            'unsubscribed' => $unsubscribed,
            'orders_after' => $after[0],
            'orders_after_sum' => $after[1],
            'codes_used' => $this->codesUsed($mailing),
        ];
    }

    /**
     * @return array{clicks: int, unique_clicks: int, orders_link: int, orders_link_sum: int}
     */
    private function live(Mailing $mailing): array
    {
        $links = fn (): Builder => DB::table('promo_links')->select('id')->where('mailing_id', $mailing->id);
        $clicks = DB::table('promo_link_stats')->whereIn('promo_link_id', $links())
            ->selectRaw('COALESCE(SUM(clicks), 0) as clicks, COALESCE(SUM(unique_clicks), 0) as unique_clicks')->first();
        $orders = $this->orders(DB::table('orders')->whereIn('promo_link_id', $links()));

        return [
            'clicks' => (int) ($clicks->clicks ?? 0),
            'unique_clicks' => (int) ($clicks->unique_clicks ?? 0),
            'orders_link' => $orders[0],
            'orders_link_sum' => $orders[1],
        ];
    }

    /**
     * @return array{0: int, 1: int} number and kopecks
     */
    private function orders(Builder $query): array
    {
        $row = $query->whereNull('deleted_at')->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as revenue')->first();

        return [(int) ($row->n ?? 0), Money::fromRubles((string) ($row->revenue ?? 0))];
    }

    private function codesUsed(Mailing $mailing): int
    {
        $rows = DB::table('marketing_messages')->where('mailing_id', $mailing->id);

        if ($mailing->promo_mode === MailingPromoMode::Personal) {
            return DB::table('promo_codes')->whereIn('id', (clone $rows)->whereNotNull('promo_code_id')->select('promo_code_id'))
                ->whereNotNull('customer_id')->where('usage_count', '>', 0)->count();
        }

        // A shared code: its uses by the people who were written to, since the mailing started.
        if ($mailing->promo_mode !== MailingPromoMode::Shared || $mailing->promo_code_id === null || $mailing->status === MailingStatus::Draft) {
            return 0;
        }

        return DB::table('promo_redemptions')->join('orders', 'orders.id', '=', 'promo_redemptions.order_id')
            ->where('promo_redemptions.promo_code_id', $mailing->promo_code_id)
            ->where('orders.created_at', '>=', $mailing->started_at)
            ->whereIn('orders.customer_id', (clone $rows)->where('status', MarketingMessageStatus::Sent->value)->select('customer_id'))
            ->count();
    }
}
