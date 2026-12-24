<?php

declare(strict_types=1);

namespace App\Services\Collections\Contracts;

use App\Models\Product;
use App\Services\Collections\CollectionTile;
use Illuminate\Database\Eloquent\Builder;

/**
 * What page blocks need from collections (PB-03): the products source «Подборка» and the «Подборки» tiles. Callers
 * check `ContentSettings::$collections_enabled` and the catalog section first; access to a collection itself (CL-06:
 * active, period, groups, sections its rules need) is decided by the implementation for the current viewer.
 */
interface CollectionScope
{
    /**
     * Restrict a storefront product query to the products of a collection; false (query untouched) when the
     * collection does not exist or the viewer may not see it.
     *
     * @param  Builder<Product>  $query
     */
    public function apply(Builder $query, int $collectionId): bool;

    /**
     * The collection's own order (CL-11), for a block with the «По умолчанию» sort.
     *
     * @param  Builder<Product>  $query
     */
    public function orderByDefault(Builder $query, int $collectionId): void;

    /** The page of an available collection, or null. */
    public function url(int $collectionId): ?string;

    /**
     * Tiles of available, non-empty collections in the given order; null ids = every collection of the list.
     *
     * @param  list<int>|null  $ids
     * @return list<CollectionTile>
     */
    public function tiles(?array $ids, int $limit): array;

    /** «Все подборки»: the list page, or null when it is off or empty. */
    public function indexUrl(): ?string;

    /**
     * Collections offered by the block forms, id => name.
     *
     * @return array<int, string>
     */
    public function options(): array;
}
