<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\StocktakeStatus;
use App\Models\Stocktake;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * Stocktake abilities map to the `stocktakes.*` permissions (IV-01, RB-05). A posted stocktake is never deleted
 * or changed (IV-12).
 */
class StocktakePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'stocktakes.view');
    }

    public function view(User $user, Stocktake $stocktake): bool
    {
        return $this->allows($user, 'stocktakes.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'stocktakes.create');
    }

    public function update(User $user, Stocktake $stocktake): bool
    {
        return $stocktake->status === StocktakeStatus::Draft && $this->allows($user, 'stocktakes.update');
    }

    public function delete(User $user, Stocktake $stocktake): bool
    {
        return in_array($stocktake->status, [StocktakeStatus::Draft, StocktakeStatus::Loading], true)
            && $this->allows($user, 'stocktakes.delete');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function post(User $user, Stocktake $stocktake): bool
    {
        return $stocktake->status === StocktakeStatus::Draft && $this->allows($user, 'stocktakes.post');
    }
}
