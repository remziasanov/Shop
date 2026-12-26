<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\LoyaltyOperation;
use App\Enums\OrderStatus;
use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Models\LoyaltyReferral;
use App\Settings\LoyaltySettings;
use Illuminate\Support\Facades\DB;

/**
 * NF-150: the referral step of `shop:loyalty`: bonuses whose waiting time is over become «rewarded», invitations whose
 * term passed are closed, and waiting ones whose phones are verified by now are settled. Nothing, not even a query,
 * while the function is off or was never used.
 */
final class ReferralMaintenance
{
    public const BATCH = 200;

    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly ReferralRewards $rewards,
    ) {}

    /**
     * @return array{enabled: bool, rewarded: int, expired: int}
     */
    public function run(float $deadline): array
    {
        if (! $this->features->enabled() || ! $this->features->used()) {
            return ['enabled' => false, 'rewarded' => 0, 'expired' => 0];
        }

        // Every step changes the rows it selects, so the next run resumes by itself.
        $rewarded = $this->inBatches($deadline, function (): int {
            $now = now();
            $ids = DB::table('loyalty_referrals')->where('status', ReferralStatus::Qualified->value)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('loyalty_lots')
                    ->whereColumn('loyalty_lots.order_id', 'loyalty_referrals.order_id')
                    ->whereIn('loyalty_lots.source', [LoyaltyOperation::ReferralFriend->value, LoyaltyOperation::ReferralReferrer->value])
                    ->whereNull('loyalty_lots.closed_at')->where('loyalty_lots.available_at', '>', $now))
                ->orderBy('id')->limit(self::BATCH)->pluck('id')->all();

            return $ids === [] ? 0 : DB::table('loyalty_referrals')->whereIn('id', $ids)->where('status', ReferralStatus::Qualified->value)
                ->update(['status' => ReferralStatus::Rewarded->value, 'rewarded_at' => $now, 'updated_at' => $now]);
        });

        $expired = $this->inBatches($deadline, function (): int {
            $now = now();
            $limit = $now->copy()->subDays($this->settings->referral_order_days);
            // A reviewed invitation with an order waits for the staff.
            $open = fn ($query) => $query->where('created_at', '<', $limit)->where(fn ($inner) => $inner
                ->where('status', ReferralStatus::Registered->value)
                ->orWhere(fn ($review) => $review->where('status', ReferralStatus::Review->value)->whereNull('order_id')));
            $ids = DB::table('loyalty_referrals')->where($open)->orderBy('id')->limit(self::BATCH)->pluck('id')->all();

            return $ids === [] ? 0 : DB::table('loyalty_referrals')->whereIn('id', $ids)->where($open)->update([
                'status' => ReferralStatus::Rejected->value, 'reject_reason' => ReferralReject::Expired->value, 'updated_at' => $now,
            ]);
        });

        // The friend completed an order while the function did not work: the invitation cannot earn a bonus any more.
        $this->inBatches($deadline, function (): int {
            $open = fn ($query) => $query->whereIn('status', [ReferralStatus::Registered->value, ReferralStatus::Review->value])->whereNull('order_id')
                ->whereExists(fn ($orders) => $orders->selectRaw('1')->from('orders')->whereColumn('orders.customer_id', 'loyalty_referrals.friend_id')
                    ->where('orders.status', OrderStatus::Completed->value));
            $ids = DB::table('loyalty_referrals')->where($open)->orderBy('id')->limit(self::BATCH)->pluck('id')->all();

            return $ids === [] ? 0 : DB::table('loyalty_referrals')->whereIn('id', $ids)->whereNull('order_id')->update([
                'status' => ReferralStatus::Rejected->value, 'reject_reason' => ReferralReject::Inactive->value, 'updated_at' => now(),
            ]);
        });

        $waiting = LoyaltyReferral::query()->where('status', ReferralStatus::Registered->value)->whereNotNull('order_id')
            ->whereHas('friend', fn ($query) => $query->whereNotNull('phone_verified_at'))
            ->whereHas('referrer', fn ($query) => $query->whereNotNull('phone_verified_at'))
            ->orderBy('id')->limit(self::BATCH)->pluck('id');

        foreach ($waiting as $id) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $this->rewards->settleWaiting((int) $id);
        }

        return ['enabled' => true, 'rewarded' => $rewarded, 'expired' => $expired];
    }

    /**
     * @param  callable(): int  $step  changes one batch and returns how many rows
     */
    private function inBatches(float $deadline, callable $step): int
    {
        $total = 0;

        do {
            $changed = $step();
            $total += $changed;
        } while ($changed === self::BATCH && microtime(true) < $deadline);

        return $total;
    }
}
