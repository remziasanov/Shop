<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LoyaltyReferral;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Loyalty\ReferralFeatures;

/**
 * NF-149, LP-45: «Приглашения» need `loyalty.view`; decisions need `loyalty.referrals`. Invitations are made only by a
 * registration and are never edited or deleted by hand.
 */
class LoyaltyReferralPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(ReferralFeatures::class)->sectionVisible() && $this->allows($user, 'loyalty.view');
    }

    public function view(User $user, LoyaltyReferral $referral): bool
    {
        return $this->viewAny($user);
    }

    public function decide(User $user, LoyaltyReferral $referral): bool
    {
        return $this->viewAny($user) && $this->allows($user, 'loyalty.referrals');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, LoyaltyReferral $referral): bool
    {
        return false;
    }

    public function delete(User $user, LoyaltyReferral $referral): bool
    {
        return false;
    }
}
