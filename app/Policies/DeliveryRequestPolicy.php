<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DeliveryRequest;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Delivery\DeliveryFeatures;

/** DL-14: `settings.delivery.view`; the journal is read only. */
class DeliveryRequestPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(DeliveryFeatures::class)->carriers() && $this->allows($user, 'settings.delivery.view');
    }

    public function view(User $user, DeliveryRequest $request): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DeliveryRequest $request): bool
    {
        return false;
    }

    public function delete(User $user, DeliveryRequest $request): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
