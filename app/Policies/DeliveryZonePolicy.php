<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DeliveryZone;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Delivery\DeliveryFeatures;

/** DZ-01: `delivery_zones.view|create|update|delete`; nothing is allowed while zones are off. */
class DeliveryZonePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'view');
    }

    public function view(User $user, DeliveryZone $zone): bool
    {
        return $this->permits($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->permits($user, 'create');
    }

    public function update(User $user, DeliveryZone $zone): bool
    {
        return $this->permits($user, 'update');
    }

    public function delete(User $user, DeliveryZone $zone): bool
    {
        return $this->permits($user, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function permits(User $user, string $action): bool
    {
        return app(DeliveryFeatures::class)->zones() && $this->allows($user, 'delivery_zones.'.$action);
    }
}
