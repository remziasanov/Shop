<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MarketingMessage;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Marketing\MarketingFeatures;

/**
 * ML-11: the log of advertising messages is read only, with `mailings.view`, while at least one feature is on.
 */
class MarketingMessagePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(MarketingFeatures::class)->any() && $this->allows($user, 'mailings.view');
    }

    public function view(User $user, MarketingMessage $message): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, MarketingMessage $message): bool
    {
        return false;
    }

    public function delete(User $user, MarketingMessage $message): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
