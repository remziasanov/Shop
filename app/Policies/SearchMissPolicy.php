<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SearchMiss;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * «Искали — не нашли» is filled by the storefront only; staff read and delete rows (NF-65).
 */
class SearchMissPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'search_misses.view');
    }

    public function view(User $user, SearchMiss $record): bool
    {
        return $this->allows($user, 'search_misses.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SearchMiss $record): bool
    {
        return false;
    }

    public function delete(User $user, SearchMiss $record): bool
    {
        return $this->allows($user, 'search_misses.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'search_misses.delete');
    }
}
