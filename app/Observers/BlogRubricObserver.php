<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\AuditAction;
use App\Models\BlogRubric;
use App\Services\Blog\BlogCache;
use App\Services\Catalog\RedirectService;
use App\Services\Catalog\SlugService;
use App\Services\Users\AuditLogger;

/**
 * Slug and 301 of a rubric, the catalog version (BL-05, BL-12) and the journal of deletions (BL-23).
 */
final class BlogRubricObserver
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly RedirectService $redirects,
        private readonly BlogCache $cache,
        private readonly AuditLogger $audit,
    ) {}

    public function saving(BlogRubric $rubric): void
    {
        if (! $rubric->exists || $rubric->isDirty('slug') || trim((string) $rubric->slug) === '') {
            $rubric->slug = $this->slugs->resolve('blog_rubrics', $rubric->slug, (string) $rubric->name, $rubric->id);
        }

        foreach (['description', 'meta_title', 'meta_description'] as $field) {
            $value = trim((string) $rubric->getAttribute($field));
            $rubric->setAttribute($field, $value === '' ? null : $value);
        }
    }

    public function updated(BlogRubric $rubric): void
    {
        if ($rubric->wasChanged('slug')) {
            $live = ($rubric->is_active || (bool) $rubric->getOriginal('is_active')) && $rubric->posts()->visible()->exists();
            $this->redirects->record('/blog/rubric/'.$rubric->getOriginal('slug'), '/blog/rubric/'.$rubric->slug, $live);
        }
    }

    public function saved(BlogRubric $rubric): void
    {
        $this->cache->changed();
    }

    public function deleted(BlogRubric $rubric): void
    {
        $this->audit->record(AuditAction::BlogRubricDeleted, subject: $rubric, data: ['title' => $rubric->name]);
        $this->cache->changed();
    }
}
