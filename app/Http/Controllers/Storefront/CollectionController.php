<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BlockPlace;
use App\Enums\CatalogSort;
use App\Enums\StorefrontSection;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\BuildsListing;
use App\Http\Requests\CatalogFilterRequest;
use App\Models\Collection;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Blocks\BlockRenderer;
use App\Services\Catalog\CategoryTree;
use App\Services\Collections\CollectionCounts;
use App\Services\Collections\CollectionFilters;
use App\Services\Collections\Collections;
use App\Services\Content\HtmlSanitizer;
use App\Services\Seo\SeoBuilder;
use App\Settings\ContentSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class CollectionController extends Controller
{
    use BuildsListing;

    public const PER_PAGE = 24;

    /**
     * CL-15: tiles of the available, non-empty collections of the list.
     */
    public function index(Request $request, Collections $collections, ContentSettings $settings, SeoBuilder $seo, ViewerContext $viewer): View
    {
        abort_unless($settings->collections_index_enabled, 404);
        $viewer->requireSection(StorefrontSection::Catalog);

        $listed = $collections->listed($viewer->access());
        abort_if($listed === [], 404);

        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginator = new LengthAwarePaginator(array_slice($listed, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($listed), self::PER_PAGE, $page, ['path' => route('collections.index')]);

        $tiles = array_map(fn (array $row): array => [
            'name' => $row['collection']->name,
            'url' => $collections->url($row['collection']),
            'summary' => $row['collection']->summary,
            'image' => $collections->imageUrl($row['collection']),
            'count' => $row['count'],
        ], $paginator->items());

        $trail = [
            ['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')],
            ['name' => $settings->collections_title, 'url' => null],
        ];
        $canonical = route('collections.index').($page > 1 ? '?page='.$page : '');
        $private = $viewer->noindexUnlessGuestSees(fn ($guest): bool => $guest->allowsSection(StorefrontSection::Catalog));
        $meta = $seo->collectionList($settings->collections_title, $settings->collections_meta_title, $settings->collections_meta_description, $canonical, $trail, $page);

        return view('storefront.collections.index', [
            'heading' => $settings->collections_title,
            'tiles' => $tiles,
            'paginator' => $paginator,
            'breadcrumbs' => $trail,
            'canonical' => $canonical,
            'seo' => $private ? $meta->withRobots('noindex,nofollow') : $meta,
        ]);
    }

    /**
     * CL-10: the collection with its products, filters and blocks.
     */
    public function show(
        string $slug,
        CatalogFilterRequest $request,
        Collections $collections,
        CollectionCounts $counts,
        CollectionFilters $filtersFactory,
        ContentSettings $settings,
        CategoryTree $tree,
        HtmlSanitizer $sanitizer,
        SeoBuilder $seo,
        ViewerContext $viewer,
        BlockRenderer $renderer,
    ): View|RedirectResponse {
        $collection = Collection::query()->where('slug', $slug)->firstOrFail();
        // Switched off, outside the period or not for the group: as if it did not exist (CL-09, CG-10).
        abort_unless($collections->isPublished($collection, $viewer->group()->id), 404);
        $viewer->requireSection(StorefrontSection::Catalog);
        $access = $viewer->access();
        // CL-06: a condition is never silently dropped.
        abort_unless($collections->isAvailable($collection, $access), 404);

        $scope = $filtersFactory->for($collection, $access);
        $filterCategoryId = $collection->filter_category_id !== null && $tree->node($collection->filter_category_id) !== null
            ? $collection->filter_category_id
            : null;

        if ($filterCategoryId !== null && ($normalized = $this->normalizedFilterUrl($request, $filterCategoryId, route('collections.show', $collection->slug), $scope)) !== null) {
            return redirect()->to($normalized, 301);
        }

        $listing = $this->listing($request, categoryId: $filterCategoryId, scope: $scope);
        $paginator = $listing['paginator'];
        $page = $paginator->currentPage();
        $filtered = $listing['filters']->hasFilters();

        $guest = $viewer->guestAccess();

        // The unfiltered total of a guest is the guest number: no query of its own.
        if (! $filtered && $access->cacheKey() === $guest->cacheKey()) {
            $counts->put($collection->id, $guest, $paginator->total());
        }

        $empty = ! $filtered && $paginator->total() === 0;
        $guestCount = $counts->for([$collection], $guest)[$collection->id] ?? 0;

        $trail = [['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')]];

        if ($settings->collections_index_enabled) {
            $trail[] = ['name' => $settings->collections_title, 'url' => route('collections.index')];
        }

        $trail[] = ['name' => $collection->name, 'url' => null];

        // CL-19, CL-20.
        $base = route('collections.show', $collection->slug);
        $chosen = $filtered || $listing['filters']->sort !== CatalogSort::Default;
        $duplicate = $collections->duplicateCategoryId($collection);
        $canonical = $chosen || $page === 1 ? $base : $base.'?page='.$page;
        $noindex = $chosen || $empty || $collection->noindex || $guestCount < $collections->minProducts();

        if ($duplicate !== null && ($node = $tree->node($duplicate)) !== null) {
            $canonical = route('catalog.category', $node->slug);
            $noindex = true;
        }

        $description = $sanitizer->sanitize($collection->description);
        $first = ! $filtered && $page === 1;
        $top = $renderer->place(BlockPlace::CollectionTop, $collection->id, $first ? $collection->blocks_top : null, $description === '');
        $bottom = $renderer->place(BlockPlace::CollectionBottom, $collection->id, $first ? $collection->blocks_bottom : null);

        $meta = $seo->collection($collection, $canonical, $trail, $page, $collections->imageUrl($collection, true));
        $private = $viewer->noindexUnlessGuestSees(fn ($guest): bool => $collections->isAvailable($collection, $guest));

        if ($private) {
            $meta = $meta->withRobots('noindex,nofollow');
        } elseif ($noindex) {
            $meta = $meta->withRobots('noindex,follow');
        } else {
            /** @var list<Product> $products */
            $products = array_values($paginator->items());
            $meta = $seo->withItemList($meta, $collection->name, $guestCount, ($page - 1) * $paginator->perPage(), $products);
        }

        return view('storefront.collections.show', $listing + [
            'collection' => $collection,
            'description' => $first ? $description : '',
            'isEmpty' => $empty,
            'emptyText' => $empty ? __('collections.storefront.empty') : null,
            'blocksTopHtml' => $top['html'],
            'blocksBottomHtml' => $bottom['html'],
            'preloadImages' => $top['preload'],
            'breadcrumbs' => $trail,
            'canonical' => $canonical,
            'seo' => $seo->withFaq($meta, $bottom['faq']),
        ]);
    }
}
