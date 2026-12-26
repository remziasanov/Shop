<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * LP-39: the invitation is made only when a new account finishes its registration.
 */
final class ReferralBinding
{
    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly ReferralAttribution $attribution,
        private readonly ReferralChecks $checks,
        private readonly ReferralRewards $rewards,
        private readonly LoyaltyLedger $ledger,
    ) {}

    /** The referrer of the visitor's mark, taken before the registration is confirmed; null while the function is off. */
    public function mark(Request $request): ?int
    {
        return $this->features->enabled() ? $this->attribution->current($request) : null;
    }

    /** The registration was confirmed: the invitation of the referrer of the mark. */
    public function registered(Customer $friend, int $referrerId): void
    {
        $referrer = Customer::query()->find($referrerId);

        if ($this->features->enabled() && $referrer !== null && $referrer->id !== $friend->id) {
            $this->bind($friend, $referrer);
        }
    }

    public function bind(Customer $friend, Customer $referrer): ?LoyaltyReferral
    {
        try {
            $referral = DB::transaction(function () use ($friend, $referrer): LoyaltyReferral {
                $referral = LoyaltyReferral::query()->create(['referrer_id' => $referrer->id, 'friend_id' => $friend->id, 'status' => ReferralStatus::Registered]);

                $reason = match (true) {
                    $referrer->is_blocked || $referrer->anonymized_at !== null => ReferralReject::Blocked,
                    $this->checks->samePhone($referrer, $friend) => ReferralReject::SelfInvite,
                    $this->checks->phoneReused($friend, $referral->id) => ReferralReject::PhoneReused,
                    $this->checks->existingCustomer($friend, now()) => ReferralReject::ExistingCustomer,
                    default => null,
                };

                if ($reason !== null) {
                    $this->rewards->reject($referral, $reason);
                } else {
                    $this->rewards->suspect($referral, $this->checks->flags($referrer, $friend, null));
                }

                return $referral;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // A customer has one inviter, for ever.
            return null;
        }

        $this->features->markUsed();

        // Only an invitation that can still earn a bonus: a refused one never touches an account.
        if ($referral->status !== ReferralStatus::Rejected) {
            $this->ledger->ensureAccounts([$referrer->id, $friend->id]);
        }

        return $referral;
    }
}
