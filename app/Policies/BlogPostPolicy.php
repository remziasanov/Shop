<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BlogPost;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Blog\BlogPostSaver;

/**
 * BL-23: `blog.*`. A published or scheduled article is edited and deleted only with `blog.publish` as well.
 */
class BlogPostPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'blog.view');
    }

    public function view(User $user, BlogPost $post): bool
    {
        return $this->allows($user, 'blog.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'blog.create');
    }

    public function update(User $user, BlogPost $post): bool
    {
        return app(BlogPostSaver::class)->canUpdate($user, $post);
    }

    public function delete(User $user, BlogPost $post): bool
    {
        return app(BlogPostSaver::class)->canDelete($user, $post);
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'blog.delete');
    }

    public function publish(User $user, BlogPost $post): bool
    {
        return $this->allows($user, 'blog.publish');
    }

    public function publishAny(User $user): bool
    {
        return $this->allows($user, 'blog.publish');
    }
}
