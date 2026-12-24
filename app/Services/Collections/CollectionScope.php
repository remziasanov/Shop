<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\CatalogQuery;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\Contracts\CollectionScope as Contract;
use App\Settings\ContentSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * What page blocks show of collections for the current viewer (PB-03).
 */
final class CollectionScope implements Contract
{
    /** @var array<string, Collection|null> one row per collection, however many blocks ask for it */
    private array $found = [];

    /** @var array<string, list<array{collection: Collection, count: int}>> */
    private array $listed = [];

    public function __construct(
        private readonly Collections $collections,
        private readonly CollectionFilters $filters,
        private readonly ViewerContext $viewer,
    ) {}

    public function apply(Builder $query, int $collectionId): bool
    {
        $collection = $this->available($collectionId);

        if ($collection === null) {
            return false;
        }

        $this->filters->for($collection, $this->viewer->access())->apply($query);

        return true;
    }

    public function orderByDefault(Builder $query, int $collectionId): void
    {
        $collection = $this->available($collectionId);

        if ($collection === null) {
            return;
        }

        $sort = $this->filters->for($collection, $this->viewer->access())->orderByDefault($query);

        if ($sort !== null) {
            app(CatalogQuery::class)->applySort($query, $sort);
        }
    }

    public function url(int $collectionId): ?string
    {
        $collection = $this->available($collectionId);

        return $collection === null ? null : $this->collections->url($collection);
    }

    public function tiles(?array $ids, int $limit): array
    {
        $tiles = [];

        foreach (array_slice($this->listed($ids), 0, $limit) as $row) {
            $tiles[] = new CollectionTile($row['collection']->name, $this->collections->url($row['collection']), $row['count'], $this->collections->imageUrl($row['collection']));
        }

        return $tiles;
    }

    public function indexUrl(): ?string
    {
        if (! app(ContentSettings::class)->collections_index_enabled || $this->listed(null) === []) {
            return null;
        }

        return route('collections.index', [], false);
    }

    public function options(): array
    {
        return Collection::query()->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
    }

    private function available(int $collectionId): ?Collection
    {
        $key = CatalogVersion::current().':'.$collectionId;

        if (! array_key_exists($key, $this->found)) {
            $this->found[$key] = Collection::query()->find($collectionId, Collections::COLUMNS);
        }

        $collection = $this->found[$key];

        return $collection !== null && $this->collections->isAvailable($collection, $this->viewer->access()) ? $collection : null;
    }

    /**
     * @param  list<int>|null  $ids
     * @return list<array{collection: Collection, count: int}>
     */
    private function listed(?array $ids): array
    {
        if (! $this->collections->enabled()) {
            return [];
        }

        $access = $this->viewer->access();
        $key = CatalogVersion::current().':'.$access->cacheKey().':'.($ids === null ? 'all' : implode(',', $ids));

        return $this->listed[$key] ??= $this->collections->listed($access, $ids);
    }
}
