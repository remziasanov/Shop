<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\CollectionMode;
use App\Enums\StorefrontSection;
use App\Models\Collection;
use App\Models\Product;
use App\Services\Access\AccessSet;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryTree;
use App\Services\Media\ImageProcessor;
use App\Settings\ContentSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Who sees which collection (CL-01, CL-06, CL-09), its lists, its address and whether it may be indexed (CL-19, CL-20).
 */
final class Collections
{
    /** What the storefront reads of a collection outside its own page (no description, blocks or meta). */
    public const COLUMNS = ['id', 'name', 'slug', 'summary', 'image_path', 'mode', 'rules', 'default_sort', 'is_active', 'starts_at', 'ends_at', 'visible_group_ids', 'sort_order'];

    /**
     * The filter page map of one catalog version, read once per instance (the sitemap asks thousands of times).
     *
     * @var array<string, array<string, list<array{id: int, slug: string, rules: array<string, mixed>, starts: int|null, ends: int|null}>>>
     */
    private array $filterPagesMemo = [];

    public function __construct(
        private readonly CollectionCounts $counts,
        private readonly CollectionFilters $filters,
        private readonly CollectionDuplicates $duplicates,
        private readonly CategoryTree $tree,
        private readonly CatalogAccess $catalog,
    ) {}

    public function enabled(): bool
    {
        return app(ContentSettings::class)->collections_enabled;
    }

    public function isCurrent(Collection $collection, ?CarbonInterface $now = null): bool
    {
        $now ??= now();

        return ($collection->starts_at === null || $collection->starts_at->lte($now))
            && ($collection->ends_at === null || $collection->ends_at->gte($now));
    }

    /** Active, inside its period and shown to the group; says nothing about sections. */
    public function isPublished(Collection $collection, ?int $groupId): bool
    {
        return $collection->is_active && $this->isCurrent($collection) && $collection->isVisibleToGroup($groupId);
    }

    /** CL-06: everything a viewer needs to open the collection. */
    public function isAvailable(Collection $collection, AccessSet $access): bool
    {
        return $this->enabled()
            && $access->allowsSection(StorefrontSection::Catalog)
            && $this->isPublished($collection, $access->groupId)
            && ($collection->mode === CollectionMode::Manual || CollectionRules::fromArray($collection->rules)->allowedFor($access));
    }

    public function url(Collection $collection): string
    {
        return route('collections.show', $collection->slug, false);
    }

    /** The 800 px image, or with `$large` the 1600 px one for Open Graph. */
    public function imageUrl(Collection $collection, bool $large = false): ?string
    {
        if ($collection->image_path === null || $collection->image_path === '') {
            return null;
        }

        $path = $large ? CollectionImages::large($collection->image_path) : $collection->image_path;

        return Storage::disk(ImageProcessor::DISK)->url($path);
    }

    /**
     * Available and non-empty collections with their numbers (CL-14, CL-15): the given ids in their order, or every
     * collection of the list.
     *
     * @param  list<int>|null  $ids
     * @return list<array{collection: Collection, count: int}>
     */
    public function listed(AccessSet $access, ?array $ids = null): array
    {
        if (! $this->enabled() || ! $access->allowsSection(StorefrontSection::Catalog)) {
            return [];
        }

        $query = Collection::query()->where('is_active', true)
            ->tap(fn (Builder $query) => $this->current($query))
            ->orderBy('sort_order')->orderBy('id');

        $ids === null ? $query->where('in_index', true) : $query->whereIn('id', $ids);

        $collections = $query->get(self::COLUMNS)->filter(fn (Collection $collection): bool => $this->isAvailable($collection, $access))->values();

        if ($ids !== null) {
            $order = array_flip($ids);
            $collections = $collections->sortBy(fn (Collection $collection): int => $order[$collection->id])->values();
        }

        $counts = $this->counts->for($collections, $access);
        $listed = [];

        foreach ($collections as $collection) {
            if (($counts[$collection->id] ?? 0) > 0) {
                $listed[] = ['collection' => $collection, 'count' => $counts[$collection->id]];
            }
        }

        return $listed;
    }

    /**
     * @param  Builder<Collection>  $query
     * @return Builder<Collection>
     */
    private function current(Builder $query): Builder
    {
        $now = now();

        return $query->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
    }

    /** CL-20 (а): the category page that lists the same products, when it exists. */
    public function duplicateCategoryId(Collection $collection): ?int
    {
        if ($collection->mode !== CollectionMode::Rules) {
            return null;
        }

        $id = $this->duplicates->categoryOnly(CollectionRules::fromArray($collection->rules));

        return $id !== null && $this->tree->isVisible($id) ? $id : null;
    }

    /**
     * CL-19, CL-21: the collections search engines may list (guest view, not category duplicates), read in chunks of 100
     * so that the numbers of each chunk take one query. For the sitemap, llms.txt and IndexNow.
     *
     * @return list<Collection>
     */
    public function indexable(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $guest = $this->catalog->guest();
        $min = $this->minProducts();
        $indexable = [];

        Collection::query()->where('is_active', true)->where('noindex', false)
            ->tap(fn (Builder $query) => $this->current($query))
            ->chunkById(CollectionCounts::CHUNK, function ($chunk) use (&$indexable, $guest, $min): void {
                $visible = $chunk->filter(fn (Collection $collection): bool => $this->isAvailable($collection, $guest) && $this->duplicateCategoryId($collection) === null);
                $counts = $this->counts->for($visible, $guest);

                foreach ($visible as $collection) {
                    if (($counts[$collection->id] ?? 0) >= $min) {
                        $indexable[] = $collection;
                    }
                }
            });

        usort($indexable, fn (Collection $a, Collection $b): int => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id]);

        return $indexable;
    }

    public function minProducts(): int
    {
        return max(1, app(ContentSettings::class)->collections_index_min_products);
    }

    /**
     * CL-20 (б): the collection that replaces the filter page «category + value», or null. No query while collections
     * are off; one query on a cold cache (plus the number of products when a collection matches).
     */
    public function filterPageCollection(int $categoryId, int $attributeId, int $valueId): ?string
    {
        return $this->filterPageCollections($categoryId, [[$attributeId, $valueId]])[$attributeId.':'.$valueId] ?? null;
    }

    /**
     * The same for many values of one category at once: the numbers of all matching collections are one lookup.
     *
     * @param  list<array{int, int}>  $pairs  [attribute id, value id]
     * @return array<string, string> «attribute:value» => address, only for the pages a collection replaces
     */
    public function filterPageCollections(int $categoryId, array $pairs): array
    {
        if ($pairs === [] || ! $this->enabled()) {
            return [];
        }

        $map = $this->filterPages();
        $now = now()->getTimestamp();
        $found = [];

        foreach ($pairs as [$attributeId, $valueId]) {
            // The first one inside its period: a finished or future twin does not hide a current one.
            foreach ($map[$categoryId.':'.$attributeId.':'.$valueId] ?? [] as $entry) {
                if (($entry['starts'] === null || $entry['starts'] <= $now) && ($entry['ends'] === null || $entry['ends'] >= $now)) {
                    $found[$attributeId.':'.$valueId] = $entry;

                    break;
                }
            }
        }

        if ($found === []) {
            return [];
        }

        $counts = $this->counts->for(array_values(array_map(
            fn (array $entry): Collection => (new Collection)->forceFill(['id' => $entry['id'], 'mode' => CollectionMode::Rules->value, 'rules' => $entry['rules']]),
            $found,
        )), $this->catalog->guest());
        $min = $this->minProducts();
        $urls = [];

        foreach ($found as $key => $entry) {
            if (($counts[$entry['id']] ?? 0) >= $min) {
                $urls[$key] = route('collections.show', $entry['slug']);
            }
        }

        return $urls;
    }

    /**
     * @return array<string, list<array{id: int, slug: string, rules: array<string, mixed>, starts: int|null, ends: int|null}>>
     */
    private function filterPages(): array
    {
        $version = CatalogVersion::current();

        return $this->filterPagesMemo[$version] ??= Cache::remember('collections:filter-pages:'.$version, CollectionCounts::TTL, function (): array {
            $guest = $this->catalog->guest();
            $map = [];

            $rows = Collection::query()->where('is_active', true)->where('noindex', false)->where('mode', CollectionMode::Rules->value)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'slug', 'rules', 'visible_group_ids', 'starts_at', 'ends_at']);

            foreach ($rows as $collection) {
                $rules = CollectionRules::fromArray($collection->rules);
                $page = $this->duplicates->filterPage($rules);

                if ($page === null || ! $rules->allowedFor($guest) || ! $guest->allowsSection(StorefrontSection::Catalog) || ! $collection->isVisibleToGroup($guest->groupId)) {
                    continue;
                }

                $map[$page['category_id'].':'.$page['attribute_id'].':'.$page['value_id']][] = [
                    'id' => $collection->id,
                    'slug' => $collection->slug,
                    'rules' => $rules->toArray(),
                    'starts' => $collection->starts_at?->getTimestamp(),
                    'ends' => $collection->ends_at?->getTimestamp(),
                ];
            }

            return $map;
        });
    }

    /**
     * CL-25: the number and the first products of unsaved rules for a group.
     *
     * @return array{count: int, names: list<string>}
     */
    public function preview(CollectionRules $rules, AccessSet $access, int $limit = 12): array
    {
        $collection = (new Collection)->forceFill(['id' => 0, 'mode' => CollectionMode::Rules->value, 'rules' => $rules->toArray()]);
        $query = Product::query()->visibleTo($access);
        $this->filters->for($collection, $access)->apply($query);

        return [
            'count' => (clone $query)->count(),
            'names' => array_values($query->orderBy('sort_order')->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->pluck('name')->map(fn ($name): string => (string) $name)->all()),
        ];
    }
}
