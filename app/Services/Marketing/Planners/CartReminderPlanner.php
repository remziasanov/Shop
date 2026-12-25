<?php

declare(strict_types=1);

namespace App\Services\Marketing\Planners;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Models\Cart;
use App\Services\Marketing\Composers\CartReminderComposer;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\FrequencyCap;
use App\Services\Marketing\MarketingEligibility;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\MarketingOutbox;
use App\Settings\ReengagementSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AC-02…AC-04: carts of customers with consent that were left alone longer than the delay (but not more than a week),
 * not reminded since their last change and without a later request. The positions are checked at send time.
 */
final class CartReminderPlanner
{
    public const BATCH = 200;

    public const MAX_AGE_DAYS = 7;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly MarketingEligibility $eligibility,
        private readonly FrequencyCap $cap,
        private readonly MarketingOutbox $outbox,
        private readonly PlanningLock $lock,
    ) {}

    /** @return int carts queued, at most {@see self::BATCH} */
    public function run(float $deadline): int
    {
        if (! $this->features->isEnabled(MarketingMessageKind::AbandonedCart)) {
            return 0;
        }

        $settings = app(ReengagementSettings::class);
        $channels = array_values(array_filter([
            $settings->abandoned_cart_email ? MarketingChannel::Email : null,
            $settings->abandoned_cart_telegram ? MarketingChannel::Telegram : null,
        ]));

        if ($channels === []) {
            return 0;
        }

        $planned = 0;
        $lastId = 0;

        do {
            [$count, $seen, $lastId] = $this->lock->run(fn (): array => $this->batch($channels, $lastId, self::BATCH - $planned));
            $planned += $count;
        } while ($seen === self::BATCH && $planned < self::BATCH && microtime(true) < $deadline);

        return $planned;
    }

    /**
     * @param  list<MarketingChannel>  $channels
     * @return array{0: int, 1: int, 2: int} carts queued, candidates read, last id read
     */
    private function batch(array $channels, int $lastId, int $room): array
    {
        $carts = $this->candidates($channels, $lastId);

        if ($carts->isEmpty()) {
            return [0, 0, $lastId];
        }

        $blocked = array_flip($this->cap->blocked($carts->pluck('customer_id')->map(fn (mixed $id): int => (int) $id)->all()));
        $single = app(ReengagementSettings::class)->abandoned_cart_single_channel;
        $rows = [];
        $ids = [];

        foreach ($carts as $cart) {
            $customer = $cart->customer;

            if (count($ids) >= $room || $customer === null || isset($blocked[$customer->id]) || $cart->updated_at === null) {
                continue;
            }

            $open = array_values(array_filter($channels, fn (MarketingChannel $channel): bool => $this->eligibility->check($customer, $channel) === null));

            // AC-08: with a connected Telegram the letter may be left out.
            if ($single && in_array(MarketingChannel::Telegram, $open, true)) {
                $open = [MarketingChannel::Telegram];
            }

            if ($open === []) {
                continue;
            }

            $ids[] = $cart->id;

            foreach ($open as $channel) {
                $rows[] = [
                    'kind' => MarketingMessageKind::AbandonedCart,
                    'channel' => $channel,
                    'customer_id' => $customer->id,
                    'subject_type' => 'cart',
                    'subject_id' => $cart->id,
                    'dedupe_key' => CartReminderComposer::key($cart->id, $cart->updated_at->getTimestamp(), $channel),
                ];
            }
        }

        if ($ids !== []) {
            // Query builder: `updated_at` is the version of the cart and stays (AC-03).
            DB::table('carts')->whereIn('id', $ids)
                ->where(fn ($query) => $query->whereNull('abandoned_notified_at')->orWhereColumn('abandoned_notified_at', '<', 'updated_at'))
                ->update(['abandoned_notified_at' => now()]);
            $this->outbox->enqueueMany($rows);
        }

        return [count($ids), $carts->count(), (int) $carts->last()->id];
    }

    /**
     * @param  list<MarketingChannel>  $channels
     * @return Collection<int, Cart>
     */
    private function candidates(array $channels, int $lastId): Collection
    {
        $settings = app(ReengagementSettings::class);

        return Cart::query()
            ->select('carts.*')
            ->join('customers', 'customers.id', '=', 'carts.customer_id')
            ->where('carts.id', '>', $lastId)
            ->where('carts.updated_at', '<=', now()->subHours($settings->abandoned_cart_delay_hours))
            ->where('carts.updated_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->where(fn (Builder $query) => $query->whereNull('carts.abandoned_notified_at')->orWhereColumn('carts.abandoned_notified_at', '<', 'carts.updated_at'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('cart_items')->whereColumn('cart_items.cart_id', 'carts.id'))
            ->whereNotNull('customers.email_verified_at')
            ->whereNull('customers.anonymized_at')
            ->whereNull('customers.deletion_requested_at')
            ->where('customers.is_blocked', false)
            ->where(function (Builder $query) use ($channels): void {
                foreach ($channels as $channel) {
                    $query->orWhereNotNull('customers.'.ConsentService::column($channel));
                }
            })
            // AC-03: no order, reservation or inquiry since the last change.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('orders')
                ->whereColumn('orders.customer_id', 'carts.customer_id')
                ->whereColumn('orders.created_at', '>=', 'carts.updated_at'))
            // AC-01: not more often than the interval.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('marketing_messages')
                ->whereColumn('marketing_messages.customer_id', 'carts.customer_id')
                ->where('marketing_messages.kind', MarketingMessageKind::AbandonedCart->value)
                ->whereNotIn('marketing_messages.status', [
                    MarketingMessageStatus::Skipped->value, MarketingMessageStatus::Cancelled->value, MarketingMessageStatus::Failed->value,
                ])
                ->where('marketing_messages.created_at', '>', now()->subDays($settings->abandoned_cart_interval_days)))
            ->with('customer.telegramAccount')
            ->orderBy('carts.id')
            ->limit(self::BATCH)
            ->get();
    }
}
