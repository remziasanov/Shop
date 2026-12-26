<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use Illuminate\Database\DeadlockException;

/**
 * NF-154: an anonymized customer on either side: the signs of review go, open invitations are refused and the waiting
 * lots of the other side cancelled. The phone hash stays (LP-41). Inside the anonymizer's transaction.
 */
final class ReferralPersonalData
{
    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly ReferralRewards $rewards,
        private readonly LoyaltyLedger $ledger,
    ) {}

    public function anonymize(Customer $customer): void
    {
        if (! $this->features->used()) {
            return;
        }

        $own = fn () => LoyaltyReferral::query()
            ->where(fn ($query) => $query->where('friend_id', $customer->id)->orWhere('referrer_id', $customer->id));
        // D-345: a cancelled lot names its order, which may be a friend's: orders before invitations and accounts.
        $orderIds = $own()->where('status', ReferralStatus::Qualified->value)->whereNotNull('order_id')->pluck('order_id')->all();

        if ($orderIds !== []) {
            Order::withTrashed()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->pluck('id');
        }

        // Found by plain reads and locked by primary key: a locking read over the foreign keys would lock their gaps.
        $ids = $own()->orderBy('id')->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        $referrals = LoyaltyReferral::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

        // The order ids above come from a snapshot taken before these locks: a bonus paid meanwhile names an order that
        // is not locked. Start again, as after a deadlock (the anonymizer retries).
        $unlocked = $referrals->contains(fn (LoyaltyReferral $referral): bool => $referral->status === ReferralStatus::Qualified
            && $referral->order_id !== null && ! in_array($referral->order_id, array_map(intval(...), $orderIds), true));

        if ($unlocked) {
            throw new DeadlockException('Deadlock found when trying to get lock: an invitation was paid while it was being erased.');
        }

        $this->ledger->lockAccounts([$customer->id, ...$referrals->pluck('referrer_id')->all(), ...$referrals->pluck('friend_id')->all()]);

        foreach ($referrals as $referral) {
            $referral->review_flags = null;

            if (in_array($referral->status, [ReferralStatus::Registered, ReferralStatus::Review, ReferralStatus::Qualified], true)) {
                // The own account is emptied by the forfeit that follows.
                if ($referral->status !== ReferralStatus::Qualified || $this->rewards->cancelWaiting($referral, skip: $customer->id)) {
                    $this->rewards->reject($referral, ReferralReject::Blocked);
                }
            }

            $referral->save();
        }
    }
}
