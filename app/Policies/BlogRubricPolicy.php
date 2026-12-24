<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BlogRubric;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * BL-23: rubrics share the `blog.*` rights of the articles.
 */
class BlogRubricPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'blog.view');
    }

    public function view(User $user, BlogRubric $rubric): bool
    {
        return $this->allows($user, 'blog.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'blog.create');
    }

    public function update(User $user, BlogRubric $rubric): bool
    {
        return $this->allows($user, 'blog.update');
    }

    public function delete(User $user, BlogRubric $rubric): bool
    {
        return $this->allows($user, 'blog.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'blog.delete');
    }

    public function reorder(User $user): bool
    {
        return $this->allows($user, 'blog.update');
    }
}
