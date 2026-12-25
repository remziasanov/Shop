<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\StocktakeStatus;
use App\Models\Stocktake;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Settings\WarehouseSettings;

/**
 * Stocktake abilities map to the `stocktakes.*` permissions (IV-01, RB-05). A posted stocktake is never deleted
 * or changed (IV-12). While the switch is off nobody may do anything (IV-01).
 */
class StocktakePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'view');
    }

    public function view(User $user, Stocktake $stocktake): bool
    {
        return $this->permits($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->permits($user, 'create');
    }

    public function update(User $user, Stocktake $stocktake): bool
    {
        return $stocktake->status === StocktakeStatus::Draft && $this->permits($user, 'update');
    }

    public function delete(User $user, Stocktake $stocktake): bool
    {
        return in_array($stocktake->status, [StocktakeStatus::Draft, StocktakeStatus::Loading], true)
            && $this->permits($user, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function post(User $user, Stocktake $stocktake): bool
    {
        return $stocktake->status === StocktakeStatus::Draft && $this->permits($user, 'post');
    }

    private function permits(User $user, string $ability): bool
    {
        return app(WarehouseSettings::class)->stocktaking_enabled && $this->allows($user, 'stocktakes.'.$ability);
    }
}
