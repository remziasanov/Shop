<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\StorefrontSection;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\BuildsListing;
use App\Http\Requests\CatalogFilterRequest;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Search\KeyboardLayout;
use App\Services\Search\SearchMissRecorder;
use App\Services\Search\SearchNormalizer;
use App\Services\Seo\SeoBuilder;
use App\Settings\CatalogSettings;
use Illuminate\Contracts\View\View;

class SearchController extends Controller
{
    use BuildsListing;

    /**
     * SF-22: results with the same sorting and filters as the catalog; not indexed. An empty result is retried in the
     * other keyboard layout (SR-04, `exact=1` turns that off) and counted when still empty (SR-05).
     */
    public function __invoke(CatalogFilterRequest $request, SearchNormalizer $normalizer, SeoBuilder $seo, ViewerContext $viewer, KeyboardLayout $layout, SearchMissRecorder $misses): View
    {
        $viewer->requireSection(StorefrontSection::Search);
        $viewer->requireSection(StorefrontSection::Catalog);

        $term = $request->searchTerm();
        $meta = $seo->search($term);

        if ($normalizer->words($term) === []) {
            return view('storefront.search.index', ['term' => $term, 'cards' => null, 'seo' => $meta]);
        }

        $exact = $request->boolean('exact');
        $extraQuery = ['q' => $term] + ($exact ? ['exact' => '1'] : []);
        $data = $this->listing($request, null, $term, $extraQuery);
        $corrected = null;

        if ($data['paginator']->total() === 0 && ! $exact) {
            $filtered = $data['filters']->hasFilters();
            $converted = app(CatalogSettings::class)->search_layout_fix_enabled ? $layout->convert($term) : null;

            // With filters an empty page says nothing about the phrase itself, so ask without them.
            if ($converted !== null && (! $filtered || (! $this->matches($term) && $this->matches($converted)))) {
                $retry = $this->listing($request, null, $converted, $extraQuery);

                if ($filtered || $retry['paginator']->total() > 0) {
                    [$data, $corrected] = [$retry, $converted];
                }
            }
        }

        $filters = $data['filters'];

        // SR-05: only the first page without filters tells that the shop has nothing for this phrase.
        if ($corrected === null && ! $exact && $data['paginator']->total() === 0 && ! $filters->hasFilters() && $filters->page === 1) {
            $misses->record($term);
        }

        return view('storefront.search.index', $data + ['term' => $term, 'corrected' => $corrected, 'seo' => $meta]);
    }

    private function matches(string $term): bool
    {
        return Product::query()->storefront()->search($term, synonyms: true)->exists();
    }
}
