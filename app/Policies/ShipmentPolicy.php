<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Shipment;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Delivery\DeliveryFeatures;

/** SH-01, NF-127: `shipments.view` / `shipments.create`; nothing while shipments and tracking are off. */
class ShipmentPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        $features = app(DeliveryFeatures::class);

        return ($features->shipments() || $features->tracking()) && $this->allows($user, 'shipments.view');
    }

    public function view(User $user, Shipment $shipment): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, Shipment $shipment): bool
    {
        return $this->viewAny($user) && $this->allows($user, 'shipments.create');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Shipment $shipment): bool
    {
        return false;
    }

    public function delete(User $user, Shipment $shipment): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
