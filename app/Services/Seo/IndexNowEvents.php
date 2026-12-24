<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Enums\BlogPostStatus;
use App\Enums\StorefrontSection;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Import;
use App\Models\Page;
use App\Models\Product;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryTree;
use App\Services\Collections\Collections;
use App\Settings\ContentSettings;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * Which addresses a change puts into the IndexNow queue (FD-17, FD-18): only pages the «Гость» group saw before or sees
 * after it. Nothing is queued while the feature is off or an import runs (FD-19 queues the imported products afterwards).
 * `?variant=`, filter, search, cart, account, /go/ and /order/ addresses are never built here.
 */
final class IndexNowEvents
{
    private const PRODUCT_FIELDS = ['name', 'slug', 'short_description', 'description', 'meta_title', 'meta_description', 'is_active', 'category_id'];

    private const CATEGORY_FIELDS = ['name', 'slug', 'description', 'is_active', 'parent_id'];

    private const PAGE_FIELDS = ['title', 'slug', 'content', 'is_active', 'visible_group_ids'];

    private const POST_FIELDS = ['title', 'slug', 'excerpt', 'content', 'cover_path', 'meta_title', 'meta_description', 'rubric_id', 'noindex', 'published_at'];

    private const RUBRIC_FIELDS = ['name', 'slug', 'description', 'is_active'];

    private const COLLECTION_FIELDS = ['name', 'slug', 'summary', 'description', 'mode', 'rules', 'is_active', 'starts_at', 'ends_at', 'visible_group_ids', 'noindex'];

    /** @var WeakMap<Category, bool> whether the guest saw the category before the change in progress */
    private WeakMap $categoryBefore;

    /** @var WeakMap<BlogRubric, bool> rubrics that had a public page before they were deleted */
    private WeakMap $rubricBefore;

    public function __construct(
        private readonly IndexNowQueue $queue,
        private readonly CatalogAccess $access,
        private readonly CategoryTree $tree,
        private readonly Collections $collections,
    ) {
        $this->categoryBefore = new WeakMap;
        $this->rubricBefore = new WeakMap;
    }

    public function productCreated(Product $product): void
    {
        if ($product->is_active && $this->ready() && $this->guestSeesProduct(true, $product->category_id)) {
            $this->queue->add([$this->productPath($product->slug)]);
        }
    }

    public function productUpdated(Product $product): void
    {
        if (! $product->wasChanged(self::PRODUCT_FIELDS) || ! $this->ready()) {
            return;
        }

        $before = $this->guestSeesProduct((bool) $product->getOriginal('is_active'), (int) $product->getOriginal('category_id'));

        if (! $before && ! $this->guestSeesProduct($product->is_active, $product->category_id)) {
            return;
        }

        $this->queue->add([$this->productPath((string) $product->getOriginal('slug')), $this->productPath($product->slug)]);
    }

    public function productDeleted(Product $product): void
    {
        // A trashed product that is deleted for good was not on the storefront.
        if ($product->isForceDeleting() && $product->getOriginal('deleted_at') !== null) {
            return;
        }

        if ($this->ready() && $this->guestSeesProduct($product->is_active, $product->category_id)) {
            $this->queue->add([$this->productPath($product->slug)]);
        }
    }

    public function productRestored(Product $product): void
    {
        if ($this->ready() && $this->guestSeesProduct($product->is_active, $product->category_id)) {
            $this->queue->add([$this->productPath($product->slug)]);
        }
    }

    /**
     * Before the row changes: the tree and the access set still describe the old state.
     */
    public function categoryUpdating(Category $category): void
    {
        if (($category->isDirty(self::CATEGORY_FIELDS) || $this->blocksChanged($category, ['blocks_top', 'blocks_bottom'])) && $this->ready()) {
            $this->categoryBefore[$category] = $this->guestSeesCategory(
                (bool) $category->getOriginal('is_active'),
                $category->getOriginal('parent_id'),
                $category->id,
            );
        }
    }

    public function categoryUpdated(Category $category): void
    {
        if (! isset($this->categoryBefore[$category])) {
            return;
        }

        $before = $this->categoryBefore[$category];
        unset($this->categoryBefore[$category]);
        $paths = [$this->categoryPath((string) $category->getOriginal('slug')), $this->categoryPath($category->slug)];
        [$active, $parent, $id] = [(bool) $category->is_active, $category->parent_id, $category->id];

        DB::afterCommit(function () use ($before, $paths, $active, $parent, $id): void {
            // The observer may not have flushed yet: read the new tree and access set.
            $this->tree->flush();
            CatalogVersion::bump();

            if ($before || $this->guestSeesCategory($active, $parent, $id)) {
                $this->queue->add($paths);
            }
        });
    }

    public function categoryDeleting(Category $category): void
    {
        if ($this->ready() && $this->guestSeesCategory((bool) $category->is_active, $category->parent_id, $category->id)) {
            $this->categoryBefore[$category] = true;
        }
    }

    public function categoryDeleted(Category $category): void
    {
        if (isset($this->categoryBefore[$category])) {
            unset($this->categoryBefore[$category]);
            $this->queue->add([$this->categoryPath($category->slug)]);
        }
    }

    public function pageUpdated(Page $page): void
    {
        if (! ($page->wasChanged(self::PAGE_FIELDS) || $this->blocksChanged($page, ['blocks'])) || ! $this->ready()) {
            return;
        }

        $before = $this->guestSeesPage((bool) $page->getOriginal('is_active'), $page->getOriginal('visible_group_ids'));

        if ($before || $this->guestSeesPage((bool) $page->is_active, $page->visible_group_ids)) {
            $this->queue->add([$this->pagePath((string) $page->getOriginal('slug')), $this->pagePath($page->slug)]);
        }
    }

    public function pageDeleted(Page $page): void
    {
        if ($this->ready() && $this->guestSeesPage((bool) $page->is_active, $page->visible_group_ids)) {
            $this->queue->add([$this->pagePath($page->slug)]);
        }
    }

    public function blogPostCreated(BlogPost $post): void
    {
        if ($post->isVisible()) {
            $this->blogPostPublished($post);
        }
    }

    public function blogPostUpdated(BlogPost $post): void
    {
        if (! $this->blogReady()) {
            return;
        }

        $publishedAt = $post->getOriginal('published_at');
        $before = $post->getOriginal('status') === BlogPostStatus::Published && $publishedAt !== null && ! $publishedAt->isFuture();
        $after = $post->isVisible();

        if (! $before && ! $after) {
            return;
        }

        $paths = [$this->postPath((string) $post->getOriginal('slug')), $this->postPath($post->slug)];

        // The list and the rubric change when the article appears or leaves (BL-19).
        if ($before !== $after) {
            // A new article marked «Не индексировать» is not offered to search engines; its lists still change.
            $this->queue->add([...($after && $post->noindex ? [] : $paths), ...$this->blogListPaths($post->rubric_id)]);
        } elseif ($post->wasChanged(self::POST_FIELDS) || $this->blocksChanged($post, ['blocks'])) {
            $this->queue->add($paths);
        }
    }

    public function blogPostDeleted(BlogPost $post): void
    {
        if ($post->isVisible() && $this->blogReady()) {
            $this->queue->add([$this->postPath($post->slug), ...$this->blogListPaths($post->rubric_id)]);
        }
    }

    /**
     * The article became visible: its page (unless «Не индексировать»), the list and the rubric. Also used by
     * `shop:content`.
     */
    public function blogPostPublished(BlogPost $post): void
    {
        if ($this->blogReady()) {
            $this->queue->add([...($post->noindex ? [] : [$this->postPath($post->slug)]), ...$this->blogListPaths($post->rubric_id)]);
        }
    }

    public function blogRubricUpdated(BlogRubric $rubric): void
    {
        if (! $rubric->wasChanged(self::RUBRIC_FIELDS) || ! $this->blogReady()
            || ! ($rubric->is_active || (bool) $rubric->getOriginal('is_active')) || ! $rubric->posts()->visible()->exists()) {
            return;
        }

        $this->queue->add([$this->rubricPath((string) $rubric->getOriginal('slug')), $this->rubricPath($rubric->slug)]);
    }

    public function blogRubricDeleting(BlogRubric $rubric): void
    {
        if ($this->blogReady() && $rubric->is_active && $rubric->posts()->visible()->exists()) {
            $this->rubricBefore[$rubric] = true;
        }
    }

    public function blogRubricDeleted(BlogRubric $rubric): void
    {
        if (isset($this->rubricBefore[$rubric])) {
            unset($this->rubricBefore[$rubric]);
            $this->queue->add([$this->rubricPath($rubric->slug)]);
        }
    }

    public function collectionCreated(Collection $collection): void
    {
        // A new «Не индексировать» collection is not announced (CL-21).
        if (! $collection->noindex) {
            $this->queueVisibleCollection($collection);
        }
    }

    public function collectionUpdated(Collection $collection): void
    {
        if (! ($collection->wasChanged(self::COLLECTION_FIELDS) || $this->blocksChanged($collection, ['blocks_top', 'blocks_bottom'])) || ! $this->collectionsReady()) {
            return;
        }

        $original = [];

        foreach (['mode', 'rules', 'is_active', 'starts_at', 'ends_at', 'visible_group_ids'] as $field) {
            $original[$field] = $collection->getOriginal($field);
        }

        if ($this->guestSeesCollection((new Collection)->forceFill($original)) || $this->guestSeesCollection($collection)) {
            $this->queue->add([$this->collectionPath((string) $collection->getOriginal('slug')), $this->collectionPath($collection->slug)]);
        }
    }

    /** The list of a manual collection changed without a change of its row. */
    public function collectionProductsChanged(Collection $collection): void
    {
        $this->queueVisibleCollection($collection);
    }

    public function collectionDeleted(Collection $collection): void
    {
        $this->queueVisibleCollection($collection);
    }

    private function queueVisibleCollection(Collection $collection): void
    {
        if ($this->collectionsReady() && $this->guestSeesCollection($collection)) {
            $this->queue->add([$this->collectionPath($collection->slug)]);
        }
    }

    /** CL-09: a boundary of the period passed; the address is queued if the guest may see the collection in its period. */
    public function collectionPeriodCrossed(Collection $collection): void
    {
        if (! $this->collectionsReady()) {
            return;
        }

        $inPeriod = $collection->replicate()->forceFill(['starts_at' => null, 'ends_at' => null]);

        if ($this->guestSeesCollection($inPeriod)) {
            $this->queue->add([$this->collectionPath($collection->slug)]);
        }
    }

    private function blogReady(): bool
    {
        return $this->ready() && app(ContentSettings::class)->blog_enabled;
    }

    private function collectionsReady(): bool
    {
        return $this->ready() && $this->collections->enabled();
    }

    private function guestSeesCollection(Collection $collection): bool
    {
        return $this->collections->isAvailable($collection, $this->access->guest());
    }

    /** @return list<string> */
    private function blogListPaths(?int $rubricId): array
    {
        $paths = [route('blog.index', [], false)];
        $slug = $rubricId === null ? null : BlogRubric::query()->whereKey($rubricId)->where('is_active', true)->value('slug');

        if (is_string($slug)) {
            $paths[] = $this->rubricPath($slug);
        }

        return $paths;
    }

    private function postPath(string $slug): string
    {
        return route('blog.show', $slug, false);
    }

    private function rubricPath(string $slug): string
    {
        return route('blog.rubric', $slug, false);
    }

    private function collectionPath(string $slug): string
    {
        return route('collections.show', $slug, false);
    }

    /**
     * Page blocks are visible content of the owner's page. Loose comparison on purpose: MySQL reorders the keys of a
     * stored JSON object, which is not a change.
     *
     * @param  list<string>  $fields
     */
    private function blocksChanged(Category|Page|BlogPost|Collection $owner, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($owner->getAttribute($field) != $owner->getOriginal($field)) {
                return true;
            }
        }

        return false;
    }

    public function productPath(string $slug): string
    {
        return route('product.show', $slug, false);
    }

    private function categoryPath(string $slug): string
    {
        return route('catalog.category', $slug, false);
    }

    private function pagePath(string $slug): string
    {
        return route('page.show', $slug, false);
    }

    /**
     * The settings are read before the import query: with the feature off a model save costs nothing extra.
     */
    private function ready(): bool
    {
        return $this->queue->enabled() && ! Import::anyRunning();
    }

    private function guestSeesProduct(bool $active, int $categoryId): bool
    {
        $access = $this->access->guest();

        return $active
            && $access->allowsSection(StorefrontSection::Catalog)
            && $access->canSeeProductsIn($categoryId)
            && $this->tree->isVisible($categoryId);
    }

    private function guestSeesCategory(bool $active, mixed $parentId, int $id): bool
    {
        $access = $this->access->guest();

        return $active
            && $access->allowsSection(StorefrontSection::Catalog)
            && $access->canSeeCategory($id)
            && ($parentId === null || $this->tree->isVisible((int) $parentId));
    }

    private function guestSeesPage(bool $active, mixed $groups): bool
    {
        if (! $active) {
            return false;
        }

        if (! is_array($groups)) {
            return true;
        }

        $guest = CustomerGroup::guest();

        return $guest->exists && in_array($guest->id, array_map(intval(...), $groups), true);
    }
}
