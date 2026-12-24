<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Services\Blog\Contracts\BlogPosts;

/**
 * Stands in until the blog exists: the «Статьи» block renders nothing.
 */
final class NullBlogPosts implements BlogPosts
{
    public function latest(?int $rubricId, int $limit): array
    {
        return [];
    }

    public function indexUrl(?int $rubricId): ?string
    {
        return null;
    }

    public function rubricOptions(): array
    {
        return [];
    }
}
