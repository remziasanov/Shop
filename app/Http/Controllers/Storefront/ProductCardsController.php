<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\StorefrontSection;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductPresenter;
use App\Settings\CatalogSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * RL-07, RL-08 (D-224): cards of the recently viewed products as an HTML fragment, only those the visitor's group may
 * see, with its prices. Depends on the visitor: never cached, never indexed.
 */
class ProductCardsController extends Controller
{
    public const MAX_IDS = 12;

    public function __invoke(Request $request, ProductPresenter $presenter, ViewerContext $viewer, CatalogSettings $catalog): Response
    {
        abort_unless($catalog->recently_viewed_enabled && $viewer->access()->allowsSection(StorefrontSection::Catalog), 404);

        $ids = $this->ids($request->query('ids'));
        $products = Product::query()->storefront()->whereKey($ids)->with('mainImage')->get()->keyBy('id');
        $ordered = [];

        foreach ($ids as $id) {
            if ($products->has($id)) {
                $ordered[] = $products->get($id);
            }
        }

        return response()
            ->view('storefront.product.cards-fragment', ['cards' => $presenter->many($ordered)])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Digits separated by commas, at most {@see MAX_IDS}; anything else is refused.
     *
     * @return list<int>
     */
    private function ids(mixed $raw): array
    {
        abort_unless(is_string($raw) && preg_match('/\A\d{1,18}(,\d{1,18}){0,'.(self::MAX_IDS - 1).'}\z/', $raw) === 1, 422);

        return array_values(array_unique(array_map(intval(...), explode(',', $raw))));
    }
}
