<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StockMovement;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * SJ-17: the journal is read only. `stock_movements.view` opens it, `stock_movements.export` downloads it.
 */
class StockMovementPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'stock_movements.view');
    }

    public function view(User $user, StockMovement $movement): bool
    {
        return $this->allows($user, 'stock_movements.view');
    }

    public function export(User $user): bool
    {
        return $this->allows($user, 'stock_movements.export');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, StockMovement $movement): bool
    {
        return false;
    }

    public function delete(User $user, StockMovement $movement): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
