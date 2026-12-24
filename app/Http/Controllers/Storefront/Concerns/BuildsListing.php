<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Concerns;

use App\Enums\CatalogSort;
use App\Enums\StorefrontSection;
use App\Http\Requests\CatalogFilterRequest;
use App\Services\Access\AccessSet;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\AttributeFilterParser;
use App\Services\Catalog\CatalogQuery;
use App\Services\Catalog\CategoryNode;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\FacetService;
use App\Services\Catalog\FilterChips;
use App\Services\Catalog\OptionFilterParser;
use App\Services\Catalog\OptionSelection;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\ProductScope;
use App\Services\Catalog\ResolvedFilterSet;
use App\Services\Catalog\StorefrontFilterSets;
use App\Services\Search\VariantSearch;
use App\Settings\AppearanceSettings;
use Illuminate\Support\Facades\Storage;

/**
 * Data shared by every product listing page (catalog, category, search): products, brands, filters, sort.
 */
trait BuildsListing
{
    /**
     * Characteristic and option filters (FL-07, VR-19) exist only on category pages (FL-15): pass `$categoryId` there, the filters of
     * the category's set are parsed from the query string (more than 10 of them answer 404) and the facets built.
     *
     * @param  list<int>|null  $categoryIds
     * @param  array<string, mixed>  $extraQuery
     * @return array<string, mixed>
     */
    private function listing(
        CatalogFilterRequest $request,
        ?array $categoryIds = null,
        ?string $search = null,
        array $extraQuery = [],
        ?int $categoryId = null,
        ?ProductScope $scope = null,
    ): array {
        $access = app(ViewerContext::class)->access();
        $filters = $request->filters();

        $set = $categoryId !== null ? $this->filterSet($categoryId, $scope) : null;

        if ($categoryId !== null) {
            $filters = $filters->withAttributes(app(AttributeFilterParser::class)->parse($request->query(), $categoryId, $set))
                ->withOptions(app(OptionFilterParser::class)->parse($request->query(), $categoryId, $set));
        }

        $filters = $filters->restrictedTo($access);
        $result = app(CatalogQuery::class)->paginate($filters, $categoryIds, $search, $extraQuery, $scope);
        $facets = $categoryId !== null && ($categoryIds !== null || $scope !== null) ? app(FacetService::class)->forCategory($categoryId, $categoryIds, $filters, $set, $scope) : [];
        $chips = app(FilterChips::class);

        return [
            // VR-21: a card found by the article or barcode of one variant opens on that variant.
            'cards' => app(ProductPresenter::class)->many($result->products, true, $search !== null ? app(VariantSearch::class)->linksFor($search, $result->products->getCollection()) : []),
            'paginator' => $result->products,
            'brands' => $result->brands,
            'filters' => $filters,
            'sortOptions' => $this->sortOptions($access->showsPrices()),
            'showPrices' => $access->showsPrices(),
            'flagOptions' => $scope === null ? $this->flagOptions($access) : $scope->offeredFlags($this->flagOptions($access)),
            'showInStock' => $scope === null || $scope->offersInStock(),
            'gridColumns' => app(AppearanceSettings::class)->grid_columns === 3 ? 3 : 4,
            'formAction' => $request->url(),
            'extraQuery' => $extraQuery,
            'facets' => $facets,
            'optionToggle' => $set !== null && $set->hasOptions(),
            'chips' => $chips->build($filters, $request->url(), $extraQuery),
            'resetUrl' => $chips->resetUrl($request->url(), $extraQuery),
        ];
    }

    private function filterSet(int $categoryId, ?ProductScope $scope): ResolvedFilterSet
    {
        $set = app(StorefrontFilterSets::class)->for($categoryId);

        return $scope === null ? $set : $scope->filterSet($set);
    }

    /**
     * FL-07: the normalized address of a request with characteristic or option filters (`a[...]`, `o[...]`, VR-19) when
     * its query string is not the normalized one (raw `a[x][]=…`, empty min/max, another order, a value of a built-in
     * parameter written differently); null when it already is, when `a[...]` holds no valid filter, or for anything but
     * GET. Other parameters (utm_*, …) are kept as they are. The group's restrictions are not applied: a permanent
     * redirect must not depend on who asks.
     */
    private function normalizedFilterUrl(CatalogFilterRequest $request, int $categoryId, string $url, ?ProductScope $scope = null): ?string
    {
        if (! $request->isMethod('GET') || ! ($request->query->has('a') || $request->query->has('o') || $request->query->has(OptionSelection::AVAILABLE_PARAM))) {
            return null;
        }

        $set = $scope === null ? null : $this->filterSet($categoryId, $scope);
        $filters = $request->filters()
            ->withAttributes(app(AttributeFilterParser::class)->parse($request->query(), $categoryId, $set))
            ->withOptions(app(OptionFilterParser::class)->parse($request->query(), $categoryId, $set));

        // Nothing valid in `a[...]` / `o[...]` (unknown slugs, no set yet): the page shows everything, nothing to normalize.
        if ($filters->attributes->isEmpty() && $filters->options->isEmpty()) {
            return null;
        }

        $normalized = $filters->toQuery(true);

        if ($filters->page > 1) {
            $normalized['page'] = $filters->page;
        }

        $known = ['sort', 'price_from', 'price_to', 'in_stock', 'brands', 'flags', 'page', 'a', 'o', OptionSelection::AVAILABLE_PARAM];
        $raw = $request->query();
        $rawKnown = array_intersect_key($raw, array_flip($known));

        if (http_build_query($rawKnown) === http_build_query($normalized)) {
            return null;
        }

        $query = $normalized + array_diff_key($raw, array_flip($known));

        return $query === [] ? $url : $url.'?'.http_build_query($query);
    }

    /**
     * Label filters the group may use (CG-04): «хит» / «новинка» need the featured section, «скидка» the promotions
     * section and visible prices.
     *
     * @return list<string>
     */
    private function flagOptions(AccessSet $access): array
    {
        $flags = [];

        if ($access->allowsSection(StorefrontSection::Featured)) {
            $flags = ['hit', 'new'];
        }

        if ($access->allowsSection(StorefrontSection::Promotions) && $access->showsPrices()) {
            $flags[] = 'sale';
        }

        return $flags;
    }

    /**
     * Sort options; the price sorts disappear when the group sees no prices (CG-06).
     *
     * @return array<string, string>
     */
    private function sortOptions(bool $showPrices): array
    {
        $options = CatalogSort::options();

        if (! $showPrices) {
            unset($options[CatalogSort::PriceAsc->value], $options[CatalogSort::PriceDesc->value]);
        }

        return $options;
    }

    /**
     * Category tiles (SF-10, SF-11) from the cached tree: active categories only.
     *
     * @param  list<CategoryNode>  $nodes
     * @return list<array{name: string, url: string, image: string|null, count: int}>
     */
    private function tiles(array $nodes): array
    {
        $access = app(ViewerContext::class)->access();
        $counts = app(CategoryTree::class)->productCountsWithDescendants(true, $access);
        $tiles = [];

        foreach ($nodes as $node) {
            if (! $node->isActive || ! $access->canSeeCategory($node->id)) {
                continue;
            }

            $tiles[] = [
                'name' => $node->name,
                'url' => route('catalog.category', $node->slug),
                'image' => $node->imagePath !== null ? Storage::disk('public')->url($node->imagePath) : null,
                'count' => $counts[$node->id] ?? 0,
            ];
        }

        return $tiles;
    }
}
