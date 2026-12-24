<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\AuditAction;
use App\Models\Collection;
use App\Services\Blocks\BlockSaver;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\RedirectService;
use App\Services\Catalog\SlugService;
use App\Services\Collections\CollectionImages;
use App\Services\Content\HtmlSanitizer;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Slug, sanitized description, 301 on a slug change, files of a deleted collection and one change of the catalog
 * version after the write is committed (CL-08).
 */
final class CollectionObserver
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly RedirectService $redirects,
        private readonly HtmlSanitizer $sanitizer,
        private readonly BlockSaver $blocks,
        private readonly CollectionImages $images,
        private readonly AuditLogger $audit,
    ) {}

    public function saving(Collection $collection): void
    {
        if (! $collection->exists || $collection->isDirty('slug') || trim((string) $collection->slug) === '') {
            $collection->slug = $this->slugs->resolve('collections', $collection->slug, (string) $collection->name, $collection->id);
        }

        // CL-09: the change of a period is announced by the save itself; `shop:content` reports later boundaries only.
        if (! $collection->exists || $collection->isDirty(['starts_at', 'ends_at'])) {
            $collection->period_announced = $collection->periodState();
        }

        if (! $collection->exists || $collection->isDirty('description')) {
            $html = $this->sanitizer->sanitize($collection->description);
            $collection->description = $html === '' ? null : $html;
        }
    }

    public function updated(Collection $collection): void
    {
        if ($collection->wasChanged('slug')) {
            $this->redirects->record('/collections/'.$collection->getOriginal('slug'), '/collections/'.$collection->slug);
        }
    }

    public function saved(): void
    {
        DB::afterCommit(fn () => CatalogVersion::bump());
    }

    public function deleted(Collection $collection): void
    {
        $path = $collection->image_path;
        DB::afterCommit(fn () => $this->images->delete($path));
        $this->blocks->deleteObsolete($collection->blocks_top, null);
        $this->blocks->deleteObsolete($collection->blocks_bottom, null);

        if (Auth::check()) {
            $this->audit->record(AuditAction::CollectionDeleted, subject: $collection);
        }

        DB::afterCommit(fn () => CatalogVersion::bump());
    }
}
