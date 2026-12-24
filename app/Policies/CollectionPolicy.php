<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Collection;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * Collection abilities map to the `collections.*` permissions (CL-26, RB-05).
 */
class CollectionPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'collections.view');
    }

    public function view(User $user, Collection $record): bool
    {
        return $this->allows($user, 'collections.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'collections.create');
    }

    public function update(User $user, Collection $record): bool
    {
        return $this->allows($user, 'collections.update');
    }

    public function delete(User $user, Collection $record): bool
    {
        return $this->allows($user, 'collections.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'collections.delete');
    }

    public function reorder(User $user): bool
    {
        return $this->allows($user, 'collections.update');
    }
}
