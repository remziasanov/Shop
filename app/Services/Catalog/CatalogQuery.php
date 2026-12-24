<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\CatalogSort;
use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Pricing\GroupPriceSql;
use App\Settings\AppearanceSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * Storefront product listing (SF-10…SF-14, SF-20, SF-22): base scope, filters, sorting, pagination.
 */
final class CatalogQuery
{
    public const DEFAULT_PER_PAGE = 24;

    public const MAX_PER_PAGE = 100;

    public function __construct(
        private readonly AppearanceSettings $appearance,
        private readonly SalesSettings $sales,
        private readonly ViewerContext $viewer,
        private readonly AttributeFilterApplier $attributeFilters,
        private readonly OptionFilterApplier $optionFilters,
    ) {}

    public function perPage(): int
    {
        $perPage = $this->appearance->per_page;

        return $perPage >= 1 ? min($perPage, self::MAX_PER_PAGE) : self::DEFAULT_PER_PAGE;
    }

    /**
     * @param  list<int>|null  $categoryIds  limit to these categories (category + descendants); null = whole catalog
     * @param  string|null  $search  search phrase (D-019); null = no search
     * @param  array<string, mixed>  $extraQuery  additional query string parameters kept in pagination links
     */
    public function paginate(CatalogFilters $filters, ?array $categoryIds = null, ?string $search = null, array $extraQuery = [], ?ProductScope $scope = null): CatalogResult
    {
        // CG-13: the viewer's group decides which categories, filters and sorts exist at all.
        $filters = $filters->restrictedTo($this->viewer->access());
        $query = $this->filtered($this->base($categoryIds, $search, $scope), $filters, true);
        $sort = $filters->sort;

        // CL-11: «По умолчанию» of a scoped listing means the order of the scope.
        if ($sort === CatalogSort::Default && $scope !== null) {
            $sort = $scope->orderByDefault($query);
        }

        if ($sort !== null) {
            $this->applySort($query, $sort);
        }

        $products = $query
            ->with('mainImage')
            ->paginate($this->perPage())
            ->appends($extraQuery + $filters->toQuery());

        return new CatalogResult($products, $scope === null || $scope->offersBrands() ? $this->brands($filters, $categoryIds, $search, $scope) : []);
    }

    /**
     * The selection the listing shows, as a builder: visible active products of the categories with the built-in
     * filters and the characteristic filters (TZ 20.5 `apply(base, filters)`), without sort. Facets use it with
     * `$exceptAttributes` to count a characteristic without its own filter (FL-09, FL-21).
     *
     * @param  list<int>|null  $categoryIds
     * @param  list<string>  $exceptAttributes  slugs of characteristics whose filter is left out
     * @param  bool  $withoutOptions  leave out the option filters and the availability switch (option facets count variants themselves, VR-19)
     * @return Builder<Product>
     */
    public function selection(CatalogFilters $filters, ?array $categoryIds, ?string $search = null, array $exceptAttributes = [], bool $withoutOptions = false, ?ProductScope $scope = null): Builder
    {
        $filters = $filters->restrictedTo($this->viewer->access());

        return $this->filtered($this->base($categoryIds, $search, $scope), $filters, true, $exceptAttributes, $withoutOptions);
    }

    /**
     * @param  list<int>|null  $categoryIds
     * @return Builder<Product>
     */
    private function base(?array $categoryIds, ?string $search, ?ProductScope $scope = null): Builder
    {
        $query = Product::query()->storefront();
        $scope?->apply($query);

        if ($categoryIds !== null) {
            $query->whereIn('category_id', $categoryIds);
        }

        if ($search !== null) {
            $query->search($search, synonyms: true);
        }

        return $query;
    }

    /**
     * @param  Builder<Product>  $query
     * @param  list<string>  $exceptAttributes
     * @return Builder<Product>
     */
    private function filtered(Builder $query, CatalogFilters $filters, bool $withBrands, array $exceptAttributes = [], bool $withoutOptions = false): Builder
    {
        $this->attributeFilters->apply($query, $filters->attributes, $exceptAttributes);

        if (! $withoutOptions) {
            $this->optionFilters->apply($query, $filters->options);
        }

        // GP-08: the range is checked against the price of the viewer's group.
        if ($filters->priceFrom !== null || $filters->priceTo !== null) {
            self::priceRange($query, $this->groupId(), $filters->priceFrom, $filters->priceTo);
        }

        if ($filters->inStock && $this->sales->stock_tracking) {
            self::inStock($query);
        }

        if ($withBrands && $filters->brands !== []) {
            $query->whereIn('brand', $filters->brands);
        }

        if ($filters->flags !== []) {
            // Several labels are combined with OR: a product matching any selected label is shown.
            $query->where(function (Builder $flags) use ($filters): void {
                foreach ($filters->flags as $flag) {
                    match ($flag) {
                        CatalogFilters::FLAG_HIT => $flags->orWhere('is_featured', true),
                        CatalogFilters::FLAG_NEW => $flags->orWhere('is_new', true),
                        CatalogFilters::FLAG_SALE => $flags->orWhereRaw('('.GroupPriceSql::oldPrice($this->groupId()).') IS NOT NULL'),
                        default => null,
                    };
                }
            });
        }

        return $query;
    }

    /**
     * The price range of a listing or of a collection rule, in kopecks, against the price of the group (GP-08).
     * Products with a hidden price (SF-36) never match a range.
     *
     * @param  Builder<Product>  $query
     */
    public static function priceRange(Builder $query, ?int $groupId, ?int $from, ?int $to): void
    {
        if ($from === null && $to === null) {
            return;
        }

        $query->where('price_on_request', false);

        if ($from !== null) {
            // VR-07: a card with variants spans its cheapest … dearest variant; it matches when its dearest variant reaches the bound.
            $rubles = Money::toRubles($from);
            $query->where(fn (Builder $price) => $price
                ->whereRaw(GroupPriceSql::price($groupId).' >= CAST(? AS DECIMAL(12,2))', [$rubles])
                ->orWhereRaw(GroupPriceSql::variantAtLeast($groupId), [$rubles]));
        }

        if ($to !== null) {
            $query->whereRaw(GroupPriceSql::price($groupId).' <= CAST(? AS DECIMAL(12,2))', [Money::toRubles($to)]);
        }
    }

    /**
     * The condition of the «В наличии» filter.
     *
     * @param  Builder<Product>  $query
     */
    public static function inStock(Builder $query): void
    {
        $query->where(function (Builder $stock): void {
            $stock->whereNull('stock_qty')->orWhereRaw('stock_qty - reserved_qty > 0');
        });
    }

    /**
     * @param  Builder<Product>  $query
     */
    public function applySort(Builder $query, CatalogSort $sort): void
    {
        match ($sort) {
            CatalogSort::Default => $query->orderBy('sort_order')->orderByDesc('created_at')->orderByDesc('id'),
            CatalogSort::PriceAsc => $query->orderByRaw(GroupPriceSql::price($this->groupId()).' asc')->orderBy('id'),
            CatalogSort::PriceDesc => $query->orderByRaw(GroupPriceSql::price($this->groupId()).' desc')->orderBy('id'),
            CatalogSort::Name => $query->orderBy('name')->orderBy('id'),
            CatalogSort::New => $query->orderByDesc('is_new')->orderByDesc('created_at')->orderByDesc('id'),
        };
    }

    /**
     * The id of the viewer's group for the price expressions (GP-08); null for a group that is not stored.
     */
    private function groupId(): ?int
    {
        $group = $this->viewer->group();

        return $group->exists ? $group->id : null;
    }

    /**
     * Distinct brands of the current selection, computed before the brand filter itself is applied
     * so that selecting a brand does not hide the others (SF-13).
     *
     * @param  list<int>|null  $categoryIds
     * @return list<string>
     */
    private function brands(CatalogFilters $filters, ?array $categoryIds, ?string $search, ?ProductScope $scope = null): array
    {
        if (! $this->viewer->access()->allowsSection(StorefrontSection::Brands)) {
            return [];
        }

        $brands = $this->filtered($this->base($categoryIds, $search, $scope), $filters, false)
            ->reorder()
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->distinct()
            ->orderBy('brand')
            ->pluck('brand')
            ->map(fn ($brand): string => (string) $brand)
            ->all();

        // Keep selected brands visible even when the other filters leave them without products.
        foreach ($filters->brands as $selected) {
            if (! in_array($selected, $brands, true)) {
                $brands[] = $selected;
            }
        }

        return $brands;
    }
}
