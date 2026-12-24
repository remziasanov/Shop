<?php

declare(strict_types=1);

namespace App\Services\Blog\Contracts;

use App\Services\Blog\BlogPostCard;

/**
 * What the «Статьи» block needs from the blog (BL-14). Callers check `ContentSettings::$blog_enabled` first, so an
 * implementation is never asked while the blog is off.
 */
interface BlogPosts
{
    /**
     * The latest visible articles (BL-03), newest first.
     *
     * @return list<BlogPostCard>
     */
    public function latest(?int $rubricId, int $limit): array;

    /** «Все статьи»: the list of the rubric, or of the blog; null when there is no such page. */
    public function indexUrl(?int $rubricId): ?string;

    /**
     * Rubrics offered by the block form, id => name.
     *
     * @return array<int, string>
     */
    public function rubricOptions(): array;
}
