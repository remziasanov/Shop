<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StockSubscription;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * «Ожидают поступления» is filled by the storefront only; staff read and delete requests (NF-65, BS-10).
 */
class StockSubscriptionPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'stock_subscriptions.view');
    }

    public function view(User $user, StockSubscription $record): bool
    {
        return $this->allows($user, 'stock_subscriptions.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, StockSubscription $record): bool
    {
        return false;
    }

    public function delete(User $user, StockSubscription $record): bool
    {
        return $this->allows($user, 'stock_subscriptions.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'stock_subscriptions.delete');
    }
}
