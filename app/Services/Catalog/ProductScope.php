<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\CatalogSort;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * An extra restriction of a product listing (a collection, CL-07): {@see CatalogQuery} and {@see FacetService} apply it
 * to the same query a category page runs, so the listing, the brand list and the counters stay consistent.
 */
interface ProductScope
{
    /** Part of the facet cache key, unique per scope (CL-12). */
    public function cacheKey(): string;

    /** @param  Builder<Product>  $query */
    public function apply(Builder $query): void;

    /**
     * The order of the «По умолчанию» sort: either order the query here and return null, or return the catalog sort to
     * apply (CatalogSort::Default = the catalog's own order).
     *
     * @param  Builder<Product>  $query
     */
    public function orderByDefault(Builder $query): ?CatalogSort;

    /** Filters of the category set without the characteristics the scope already fixes (CL-12). */
    public function filterSet(ResolvedFilterSet $set): ResolvedFilterSet;

    /** Whether the built-in brand filter is offered. */
    public function offersBrands(): bool;

    /** Whether the built-in «В наличии» filter is offered. */
    public function offersInStock(): bool;

    /**
     * @param  list<string>  $flags
     * @return list<string> the label filters still offered
     */
    public function offeredFlags(array $flags): array;
}
