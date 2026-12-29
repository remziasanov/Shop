<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * AR-02: the dictionary of tags needs `tags.manage`.
 */
class TagPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'tags.manage');
    }

    public function view(User $user, Tag $tag): bool
    {
        return $this->allows($user, 'tags.manage');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'tags.manage');
    }

    public function update(User $user, Tag $tag): bool
    {
        return $this->allows($user, 'tags.manage');
    }

    public function delete(User $user, Tag $tag): bool
    {
        return $this->allows($user, 'tags.manage');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
