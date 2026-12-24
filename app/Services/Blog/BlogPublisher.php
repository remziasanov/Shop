<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\AuditAction;
use App\Enums\BlogPostStatus;
use App\Models\BlogPost;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of `status`, `published_at` and `announced_at` (BL-03, BL-23, BL-24). Publishing, unpublishing and
 * changing the date need `blog.publish`. There is no «scheduled» state: a published article with a future date becomes
 * visible by the query alone (D-263); {@see announceDue()} tells the rest of the shop about it.
 */
final class BlogPublisher
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly BlogCache $cache,
    ) {}

    public function canPublish(User $user): bool
    {
        return $this->permissions->allows($user, 'blog.publish');
    }

    /** @throws AuthorizationException */
    public function publish(BlogPost $post, User $user, ?CarbonInterface $at = null): void
    {
        $this->apply($post, $user, BlogPostStatus::Published, $at);
    }

    /** @throws AuthorizationException */
    public function unpublish(BlogPost $post, User $user): void
    {
        $this->apply($post, $user, BlogPostStatus::Draft, $post->published_at);
    }

    /**
     * Sets the state and the date; nothing happens when both are already so.
     *
     * @param  CarbonInterface|null  $at  null = keep the stored date; a published article without one gets the current time
     *
     * @throws AuthorizationException
     */
    public function apply(BlogPost $post, User $user, BlogPostStatus $status, ?CarbonInterface $at = null): void
    {
        $at ??= $post->published_at;

        if ($status === BlogPostStatus::Published) {
            $at ??= now();
        }

        // The form has no seconds, the column keeps whole ones.
        $sameDate = $at?->format('Y-m-d H:i') === $post->published_at?->format('Y-m-d H:i');

        if ($post->status === $status && $sameDate) {
            return;
        }

        if (! $this->canPublish($user)) {
            throw new AuthorizationException(__('blog.errors.forbidden'));
        }

        DB::transaction(function () use ($post, $user, $status, $at, $sameDate): void {
            $was = $post->status;
            $due = $status === BlogPostStatus::Published && ! $at->isFuture();

            $post->forceFill([
                'status' => $status,
                'published_at' => $sameDate ? $post->published_at : $at,
                // Visible at once: the publication itself is the announcement. A future date waits for announceDue().
                'announced_at' => $due ? ($post->announced_at ?? now()) : null,
            ])->save();

            if ($was !== $status) {
                $this->audit->record(
                    $status === BlogPostStatus::Published ? AuditAction::BlogPostPublished : AuditAction::BlogPostUnpublished,
                    $user,
                    $post,
                    ['title' => $post->title],
                );
            }
        });
    }

    /**
     * Bulk publication with one version bump (BL-12).
     *
     * @param  iterable<BlogPost>  $posts
     */
    public function publishMany(iterable $posts, User $user): int
    {
        return $this->many($posts, $user, BlogPostStatus::Published);
    }

    /** @param  iterable<BlogPost>  $posts */
    public function unpublishMany(iterable $posts, User $user): int
    {
        return $this->many($posts, $user, BlogPostStatus::Draft);
    }

    /**
     * Scheduled articles whose time has come: each is marked once (`announced_at`), the catalog version moves once.
     * `shop:content` calls this and announces the returned articles to IndexNow and the sitemap; the rest of a long
     * backlog waits for the next run.
     *
     * @return list<BlogPost>
     */
    public function announceDue(int $limit = 200): array
    {
        return $this->cache->batch(function () use ($limit): array {
            $posts = BlogPost::query()->visible()->whereNull('announced_at')->orderBy('id')->limit($limit)->lockForUpdate()->get();

            foreach ($posts as $post) {
                // Not an edit of the text: `updated_at` (sitemap lastmod, dateModified) stays.
                $post->timestamps = false;
                $post->forceFill(['announced_at' => now()])->save();
                $post->timestamps = true;
            }

            return array_values($posts->all());
        });
    }

    /** @param  iterable<BlogPost>  $posts */
    private function many(iterable $posts, User $user, BlogPostStatus $status): int
    {
        if (! $this->canPublish($user)) {
            throw new AuthorizationException(__('blog.errors.forbidden'));
        }

        return $this->cache->batch(function () use ($posts, $user, $status): int {
            $count = 0;

            foreach ($posts as $post) {
                if ($post->status !== $status) {
                    $this->apply($post, $user, $status);
                    $count++;
                }
            }

            return $count;
        });
    }
}
