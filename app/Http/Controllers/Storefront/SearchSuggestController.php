<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\StorefrontSection;
use App\Http\Controllers\Controller;
use App\Http\Requests\CatalogFilterRequest;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductPresenter;
use App\Services\Search\KeyboardLayout;
use App\Services\Search\SearchNormalizer;
use App\Services\Search\VariantSearch;
use App\Settings\CatalogSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

class SearchSuggestController extends Controller
{
    public const LIMIT = 8;

    public const MIN_LENGTH = 2;

    /**
     * SF-21: up to 8 products for the live search dropdown.
     */
    public function __invoke(CatalogFilterRequest $request, SearchNormalizer $normalizer, ProductPresenter $presenter, ViewerContext $viewer, VariantSearch $variantSearch, KeyboardLayout $layout): JsonResponse
    {
        $term = $request->searchTerm();

        // CG-04, CG-13: a group without the search or catalog section gets no suggestions (and nothing hidden leaks).
        $access = $viewer->access();

        if (! $access->allowsSection(StorefrontSection::Search) || ! $access->allowsSection(StorefrontSection::Catalog)
            || mb_strlen($normalizer->normalize($term)) < self::MIN_LENGTH) {
            return response()->json(['items' => []]);
        }

        $products = $this->find($term);
        $corrected = null;

        // SR-04: nothing found, so the phrase may have been typed in the wrong keyboard layout.
        if ($products->isEmpty() && ! $request->boolean('exact') && app(CatalogSettings::class)->search_layout_fix_enabled
            && ($converted = $layout->convert($term)) !== null) {
            $found = $this->find($converted);

            if ($found->isNotEmpty()) {
                [$products, $corrected, $term] = [$found, $converted, $converted];
            }
        }

        $items = [];
        foreach ($presenter->many($products, true, $variantSearch->linksFor($term, $products)) as $view) {
            $items[] = [
                'name' => $view->product->name,
                'sku' => $view->product->sku,
                'url' => $view->url,
                // CG-06: no price for a group that does not see prices.
                'price' => $view->priceHidden ? null : $view->price,
                'image' => $view->product->mainImage?->urlSmall(),
                // AG-05: 16 / 18 / null; the dropdown renders it as data-age, CSS does the blur.
                'age' => $view->age?->minAge(),
            ];
        }

        return response()->json(['items' => $items, 'corrected' => $corrected]);
    }

    /**
     * @return Collection<int, Product>
     */
    private function find(string $term): Collection
    {
        return Product::query()
            ->storefront()
            ->search($term, synonyms: true)
            ->with('mainImage')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();
    }
}
