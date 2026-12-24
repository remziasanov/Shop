<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\CatalogQuery;
use App\Services\Collections\Contracts\CollectionScope as Contract;
use App\Settings\ContentSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * What page blocks show of collections for the current viewer (PB-03).
 */
final class CollectionScope implements Contract
{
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

        foreach (array_slice($this->collections->listed($this->viewer->access(), $ids), 0, $limit) as $row) {
            $tiles[] = new CollectionTile($row['collection']->name, $this->collections->url($row['collection']), $row['count'], $this->collections->imageUrl($row['collection']));
        }

        return $tiles;
    }

    public function indexUrl(): ?string
    {
        if (! app(ContentSettings::class)->collections_index_enabled || $this->collections->listed($this->viewer->access()) === []) {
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
        $collection = Collection::query()->find($collectionId);

        return $collection !== null && $this->collections->isAvailable($collection, $this->viewer->access()) ? $collection : null;
    }
}
