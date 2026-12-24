<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\CatalogSort;
use App\Enums\CollectionMode;
use App\Models\Collection;
use App\Models\Product;
use App\Services\Access\AccessSet;
use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogQuery;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\ProductScope;
use App\Services\Catalog\ResolvedFilterSet;
use App\Services\Pricing\GroupPriceSql;
use App\Settings\SalesSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The WHERE conditions of one collection for one access set (CL-07): a manual list is matched against
 * `collection_products`, rules become conditions of the same query a category page runs. No membership is stored.
 * The query is expected to select from `products`.
 */
final class CollectionFilter implements ProductScope
{
    public const MANUAL_SORT = 'manual';

    public function __construct(
        private readonly Collection $collection,
        private readonly CollectionRules $rules,
        private readonly AccessSet $access,
        private readonly CategoryTree $tree,
        private readonly SalesSettings $sales,
    ) {}

    public function cacheKey(): string
    {
        return 'collection-'.$this->collection->id;
    }

    public function apply(Builder $query): void
    {
        if ($this->collection->mode === CollectionMode::Manual) {
            $query->whereIn('products.id', function (QueryBuilder $ids): void {
                $ids->select('product_id')->from('collection_products')->where('collection_id', $this->collection->id);
            });

            return;
        }

        $this->applyRules($query);
    }

    /** @param  Builder<Product>  $query */
    private function applyRules(Builder $query): void
    {
        $rules = $this->rules;

        // Defence in depth: rules nobody can satisfy must not turn into «all products».
        if (! $rules->isSufficient()) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($rules->categories !== null) {
            $ids = [];

            foreach ($rules->categories as $id) {
                array_push($ids, ...$this->tree->descendantIds($id));
            }

            $query->whereIn('products.category_id', array_values(array_unique($ids)));
        }

        if ($rules->brands !== null) {
            $query->whereIn('products.brand', $rules->brands);
        }

        foreach ($rules->attributes as $condition) {
            $query->whereExists(function (QueryBuilder $exists) use ($condition): void {
                $exists->selectRaw('1')
                    ->from('product_attribute_values as cav')
                    ->whereColumn('cav.product_id', 'products.id')
                    ->where('cav.attribute_id', $condition['attribute_id'])
                    ->whereIn('cav.attribute_value_id', $condition['value_ids']);
            });
        }

        CatalogQuery::priceRange($query, $this->access->groupId, $rules->priceFrom, $rules->priceTo);

        if ($rules->flags !== []) {
            $query->where(function (Builder $flags) use ($rules): void {
                foreach ($rules->flags as $flag) {
                    $flags->orWhere($flag === CatalogFilters::FLAG_HIT ? 'products.is_featured' : 'products.is_new', true);
                }
            });
        }

        if ($rules->discounted) {
            // CL-05: the struck-through price of the viewer's group, nothing else.
            $query->whereRaw('('.GroupPriceSql::oldPrice($this->access->groupId).') IS NOT NULL');
        }

        if ($rules->inStock && $this->sales->stock_tracking) {
            CatalogQuery::inStock($query);
        }

        if ($rules->newDays !== null) {
            $query->where('products.created_at', '>=', now()->subDays($rules->newDays));
        }
    }

    public function orderByDefault(Builder $query): ?CatalogSort
    {
        $sort = $this->collection->default_sort;

        if ($sort === self::MANUAL_SORT && $this->collection->mode === CollectionMode::Manual) {
            // The primary key (collection_id, product_id) makes this a single index probe per row.
            $query->orderBy(DB::table('collection_products')
                ->select('sort_order')
                ->whereColumn('collection_products.product_id', 'products.id')
                ->where('collection_products.collection_id', $this->collection->id))
                ->orderBy('products.id');

            return null;
        }

        $sort = CatalogSort::tryFrom($sort) ?? CatalogSort::Default;

        // CG-06: a group without prices cannot be ordered by them.
        return ! $this->access->showsPrices() && in_array($sort, [CatalogSort::PriceAsc, CatalogSort::PriceDesc], true) ? CatalogSort::Default : $sort;
    }

    public function filterSet(ResolvedFilterSet $set): ResolvedFilterSet
    {
        $fixed = $this->collection->mode === CollectionMode::Rules ? $this->rules->fixedAttributeIds() : [];

        if ($fixed === []) {
            return $set;
        }

        return new ResolvedFilterSet($set->categoryId, $set->sourceCategoryId, $set->rows
            ->reject(fn ($row): bool => $row->attribute !== null && in_array($row->attribute->id, $fixed, true))
            ->values());
    }

    public function offersBrands(): bool
    {
        return ! ($this->byRules() && $this->rules->brands !== null && count($this->rules->brands) === 1);
    }

    public function offersInStock(): bool
    {
        return ! ($this->byRules() && $this->rules->inStock && $this->sales->stock_tracking);
    }

    public function offeredFlags(array $flags): array
    {
        if (! $this->byRules()) {
            return $flags;
        }

        $fixed = count($this->rules->flags) === 1 ? $this->rules->flags : [];

        if ($this->rules->discounted) {
            $fixed[] = CatalogFilters::FLAG_SALE;
        }

        return array_values(array_diff($flags, $fixed));
    }

    private function byRules(): bool
    {
        return $this->collection->mode === CollectionMode::Rules;
    }
}
