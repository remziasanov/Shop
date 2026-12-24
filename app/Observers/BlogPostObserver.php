<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\AuditAction;
use App\Enums\BlogPostStatus;
use App\Models\BlogPost;
use App\Services\Blocks\BlockSaver;
use App\Services\Blog\BlogCache;
use App\Services\Catalog\RedirectService;
use App\Services\Catalog\SlugService;
use App\Services\Content\HtmlSanitizer;
use App\Services\Media\ImageProcessor;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Slug and 301 (SF-80), sanitized text (BL-02), one catalog version bump for changes visitors can see (BL-12),
 * files of a deleted article (BL-04).
 */
final class BlogPostObserver
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly RedirectService $redirects,
        private readonly HtmlSanitizer $sanitizer,
        private readonly BlogCache $cache,
        private readonly BlockSaver $blocks,
        private readonly AuditLogger $audit,
    ) {}

    public function saving(BlogPost $post): void
    {
        $post->title = trim((string) $post->title);

        if (! $post->exists || $post->isDirty('slug') || trim((string) $post->slug) === '') {
            $post->slug = $this->slugs->resolve('blog_posts', $post->slug, $post->title, $post->id);
        }

        if (! $post->exists || $post->isDirty('content')) {
            $html = $this->sanitizer->sanitize($post->content);
            $post->content = $html === '' ? null : $html;
        }

        foreach (['excerpt', 'cover_alt', 'author_name', 'meta_title', 'meta_description'] as $field) {
            $value = trim((string) $post->getAttribute($field));
            $post->setAttribute($field, $value === '' ? null : $value);
        }
    }

    public function updated(BlogPost $post): void
    {
        if ($post->wasChanged('slug')) {
            $this->redirects->record('/blog/'.$post->getOriginal('slug'), '/blog/'.$post->slug, $post->isVisible() || $this->wasVisible($post));
        }
    }

    public function saved(BlogPost $post): void
    {
        if (! $post->wasRecentlyCreated && $post->getChanges() === []) {
            return;
        }

        // A draft changes nothing visitors see; the original values still hold the state before this save.
        if ($post->isVisible() || $this->wasVisible($post)) {
            $this->cache->changed();
        }
    }

    public function deleted(BlogPost $post): void
    {
        $files = $post->coverFiles();
        DB::afterCommit(fn () => Storage::disk(ImageProcessor::DISK)->delete($files));
        $this->blocks->deleteObsolete($post->blocks, null);
        $this->audit->record(AuditAction::BlogPostDeleted, subject: $post, data: ['title' => $post->title]);

        if ($post->isVisible()) {
            $this->cache->changed();
        }
    }

    private function wasVisible(BlogPost $post): bool
    {
        $publishedAt = $post->getOriginal('published_at');

        return $post->getOriginal('status') === BlogPostStatus::Published
            && $publishedAt instanceof Carbon && $publishedAt->lessThanOrEqualTo(now());
    }
}
