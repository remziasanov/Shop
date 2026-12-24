<?php

declare(strict_types=1);

namespace App\Services\Blog;

/**
 * Display data of an article card (BL-08). The same for every customer group.
 */
final readonly class BlogPostCard
{
    public function __construct(
        public string $title,
        public string $url,
        public string $excerpt,
        public ?string $image = null,
        public ?int $imageWidth = null,
        public ?int $imageHeight = null,
        public string $imageAlt = '',
        public ?string $rubric = null,
        public ?string $date = null,
        public ?string $author = null,
    ) {}
}
