<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Models\BlogPost;
use App\Models\User;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffTwoFactor;
use App\Settings\ContentSettings;

/**
 * Whether a slug-change redirect into the blog may be served (BL-01, NF-101): not while the blog is off, and only when
 * the target is a page the viewer may open. Otherwise the old address answers 404; the row stays.
 */
final class BlogRedirects
{
    public function __construct(
        private readonly ContentSettings $settings,
        private readonly BlogPosts $posts,
        private readonly PermissionService $permissions,
    ) {}

    public function allows(string $target): bool
    {
        if (! $this->settings->blog_enabled) {
            return false;
        }

        if (preg_match('#^/blog/rubric/([^/]+)$#', $target, $match) === 1) {
            return $this->posts->rubrics()->contains('slug', $match[1]);
        }

        if (preg_match('#^/blog/([^/]+)$#', $target, $match) !== 1) {
            return false;
        }

        $post = BlogPost::query()->where('slug', $match[1])->first();
        $user = auth()->user();

        // BL-10: staff with `blog.view` open drafts as well.
        return $post !== null && ($post->isVisible() || ($user instanceof User && $this->permissions->allows($user, 'blog.view') && app(StaffTwoFactor::class)->allowsStaffViews($user)));
    }
}
