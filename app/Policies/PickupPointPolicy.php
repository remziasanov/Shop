<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PickupPoint;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Delivery\DeliveryFeatures;

/** PP-06: `pickup_points.view`; hiding a point needs `settings.delivery.update`. Nothing while pickup points are off. */
class PickupPointPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(DeliveryFeatures::class)->pickup() && $this->allows($user, 'pickup_points.view');
    }

    public function view(User $user, PickupPoint $point): bool
    {
        return $this->viewAny($user);
    }

    public function hide(User $user, PickupPoint $point): bool
    {
        return $this->viewAny($user) && $this->allows($user, 'settings.delivery.update');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, PickupPoint $point): bool
    {
        return false;
    }

    public function delete(User $user, PickupPoint $point): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
