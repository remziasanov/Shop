<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CustomerSegment;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Marketing\MarketingFeatures;

/**
 * SG-01: `segments.view|create|update|delete|export`, and nothing at all while segments are off.
 */
class CustomerSegmentPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->may($user, 'segments.view');
    }

    public function view(User $user, CustomerSegment $segment): bool
    {
        return $this->may($user, 'segments.view');
    }

    public function create(User $user): bool
    {
        return $this->may($user, 'segments.create');
    }

    public function update(User $user, CustomerSegment $segment): bool
    {
        return $this->may($user, 'segments.update');
    }

    public function delete(User $user, CustomerSegment $segment): bool
    {
        return $this->may($user, 'segments.delete');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function may(User $user, string $permission): bool
    {
        return app(MarketingFeatures::class)->segments() && $this->allows($user, $permission);
    }
}
