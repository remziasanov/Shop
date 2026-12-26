<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\AuditAction;
use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Exceptions\LoyaltyException;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * LP-45: the decisions of a staff member on an invitation, each with the right checked here and a journal entry.
 */
final class ReferralModeration
{
    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly ReferralRewards $rewards,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * An invitation on review goes on as usual: the bonus is paid now if the first order qualifies, otherwise it waits.
     *
     * @throws AuthorizationException|LoyaltyException
     */
    public function approve(User $actor, int $referralId): LoyaltyReferral
    {
        $this->authorize($actor);

        if (! $this->features->enabled()) {
            throw new LoyaltyException(__('loyalty.referral.errors.disabled'));
        }

        return $this->decide($referralId, function (ReferralLock $lock, ?Order $order) use ($actor): void {
            $referral = $lock->referral;

            if ($referral->status !== ReferralStatus::Review) {
                throw new LoyaltyException(__('loyalty.referral.errors.changed'));
            }

            $referral->status = ReferralStatus::Registered;
            $referral->decided_by_user_id = $actor->id;
            $referral->save();

            if ($order !== null) {
                $this->rewards->evaluate($lock, $order);
            }

            $this->audit->record(AuditAction::ReferralApproved, $actor, $referral, ['referral' => $referral->id]);
        });
    }

    /**
     * «Отклонить»: the waiting lots are cancelled; an available bonus cannot be taken back here.
     *
     * @throws AuthorizationException|LoyaltyException
     */
    public function reject(User $actor, int $referralId): LoyaltyReferral
    {
        $this->authorize($actor);

        return $this->decide($referralId, function (ReferralLock $lock) use ($actor): void {
            $referral = $lock->referral;

            if (! in_array($referral->status, [ReferralStatus::Registered, ReferralStatus::Review, ReferralStatus::Qualified], true)) {
                throw new LoyaltyException(__('loyalty.referral.errors.changed'));
            }

            if ($referral->status === ReferralStatus::Qualified && ! $this->rewards->cancelWaiting($referral, userId: $actor->id)) {
                throw new LoyaltyException(__('loyalty.referral.errors.available'));
            }

            $this->rewards->reject($referral, ReferralReject::Manual, $actor->id);
            $this->audit->record(AuditAction::ReferralRejected, $actor, $referral, ['referral' => $referral->id]);
        });
    }

    /**
     * @param  callable(ReferralLock, ?Order): void  $work
     */
    private function decide(int $referralId, callable $work): LoyaltyReferral
    {
        $this->rewards->transaction($referralId, $work);

        return LoyaltyReferral::query()->findOrFail($referralId);
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'loyalty.referrals')) {
            throw new AuthorizationException;
        }
    }
}
