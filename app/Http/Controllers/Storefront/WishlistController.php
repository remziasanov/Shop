<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\StorefrontSection;
use App\Http\Controllers\Controller;
use App\Http\Requests\ToggleFavoriteRequest;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductPresenter;
use App\Services\Seo\SeoMeta;
use App\Services\Wishlist\WishlistLimitException;
use App\Services\Wishlist\WishlistService;
use App\Settings\AppearanceSettings;
use App\Settings\CatalogSettings;
use App\Settings\GeneralSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Favorites (WL-04, WL-06). Every answer is private: it depends on the visitor.
 */
class WishlistController extends Controller
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function index(Request $request, WishlistService $wishlist, ProductPresenter $presenter, ViewerContext $viewer, CatalogSettings $catalog, AppearanceSettings $appearance, GeneralSettings $general): Response|RedirectResponse
    {
        abort_unless($catalog->wishlist_enabled, 404);
        $viewer->requireSection(StorefrontSection::Catalog);

        $paginator = $wishlist->page($request);

        // A page past the end (the last card of it was removed, an old link) is not «nothing saved».
        if ($paginator->currentPage() > $paginator->lastPage()) {
            return redirect()->route('favorites', $paginator->lastPage() > 1 ? ['page' => $paginator->lastPage()] : [])
                ->withHeaders(self::PRIVATE_HEADERS);
        }

        return response()->view('storefront.favorites', [
            'cards' => $presenter->many($paginator->items()),
            'paginator' => $paginator,
            'isGuestVisitor' => $viewer->customer() === null,
            'gridColumns' => $appearance->grid_columns === 3 ? 3 : 4,
            'seo' => new SeoMeta(title: __('wishlist.title').' — '.$general->shop_name, robots: 'noindex,nofollow'),
        ])->withHeaders(self::PRIVATE_HEADERS + ['X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function toggle(ToggleFavoriteRequest $request, WishlistService $wishlist): JsonResponse
    {
        abort_unless($wishlist->enabled(), 404);

        try {
            $result = $wishlist->toggle($request->productId(), $request);
        } catch (WishlistLimitException $e) {
            return response()->json(['message' => $e->getMessage()], 422, self::PRIVATE_HEADERS);
        }

        return response()->json($result->toArray(), 200, self::PRIVATE_HEADERS);
    }

    /**
     * The list of a signed-in customer; a guest reads the cookie itself, so it gets an empty 204.
     */
    public function state(WishlistService $wishlist, ViewerContext $viewer): Response|JsonResponse
    {
        $customer = $viewer->customer();
        abort_unless($wishlist->enabledFor($customer), 404);

        if ($customer === null) {
            return response()->noContent()->withHeaders(self::PRIVATE_HEADERS);
        }

        $ids = $wishlist->visibleIds($customer);

        return response()->json(['ids' => $ids, 'count' => count($ids)], 200, self::PRIVATE_HEADERS);
    }
}
