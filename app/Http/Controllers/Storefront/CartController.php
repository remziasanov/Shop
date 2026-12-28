<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Exceptions\SalesException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Analytics\EcommercePayload;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleFeatures;
use App\Services\Cart\CartService;
use App\Services\Discounts\TogetherOffers;
use App\Services\Sales\AvailabilityService;
use App\Settings\SalesSettings;
use App\Support\QtyLimit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    /**
     * SF-42: the page itself is the Livewire component `storefront.cart-page`.
     */
    public function show(Request $request, ViewerContext $viewer): View|RedirectResponse
    {
        // AC-06: the link of the reminder; a visitor who is not signed in comes back to the cart after signing in.
        if ($request->query('from') === 'reminder' && $viewer->customer() === null) {
            return redirect()->guest(route('customer.login'));
        }

        return view('storefront.cart');
    }

    /**
     * Plain form endpoint of the product cards (no Livewire component per card, NF-02): works without JavaScript
     * (redirect back with a flash message) and answers JSON to the Alpine enhancement. A card with variants is refused
     * here without a `variant_id` (VR-12); listings link such cards to the product page instead. The cart rules (sales
     * mode, visibility, stock) are checked in {@see CartService::add()} (SF-41).
     */
    public function add(Request $request, CartService $carts, ViewerContext $viewer, MetrikaConfig $metrika, EcommercePayload $events): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'qty' => ['nullable', 'integer', 'min:1', 'max:'.QtyLimit::MAX],
            // BN-64: ids only; the composition decides what they mean.
            'choice' => ['nullable', 'array', 'max:'.BundleFeatures::MAX_CHOICE_ROWS_LIMIT],
            'choice.*' => ['integer', 'min:1'],
        ]);
        $product = null;

        try {
            $viewer->assertNotPreview();
            $product = Product::query()->storefront()->find((int) $data['product_id'])
                ?? throw new SalesException(__('storefront_sales.add.not_found'));
            $item = $carts->add($carts->getOrCreate($request), $product, (int) ($data['qty'] ?? 1), isset($data['variant_id']) ? (int) $data['variant_id'] : null, BundleChoice::fromInput($data['choice'] ?? null));
        } catch (SalesException $e) {
            // BN-63: a bundle with a choice is bought on its page.
            $url = $product instanceof Product && $product->bundle_has_choice && ! isset($data['choice']) ? route('product.show', $product->slug) : null;

            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage(), ...($url === null ? [] : ['url' => $url])], 422)
                : back()->with('cart_error', $e->getMessage());
        }

        // AN-06: what really got into the cart.
        $unit = $item->addedQty > 0 && $metrika->tracksEcommerce()
            ? $events->cartUnit($product, $item->variant_id === null ? null : ProductVariant::query()->find($item->variant_id), $item->qty, $item->addedQty)
            : null;

        if ($request->expectsJson()) {
            return response()->json(['message' => __('storefront_sales.toast.added'), ...($unit === null ? [] : ['ecommerce' => $unit])]);
        }

        if ($unit !== null) {
            // Read once by storefront/partials/metrika.blade.php on the page the visitor returns to.
            $request->session()->flash(EcommercePayload::FLASH_ADD, EcommercePayload::encode($events->add($unit)));
        }

        return back()->with('cart_flash', __('storefront_sales.toast.added'));
    }

    /**
     * BT-05: «Добавить оба в корзину». The request carries ids only; the pair must be offered to this viewer now, and
     * prices and discounts are the server's.
     */
    public function together(Request $request, CartService $carts, ViewerContext $viewer, TogetherOffers $offers, MetrikaConfig $metrika, EcommercePayload $events, AvailabilityService $availability, SalesSettings $settings): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'companion_id' => ['required', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            // BN-72: the choice made on the card of a main bundle.
            'choice' => ['nullable', 'array', 'max:'.BundleFeatures::MAX_CHOICE_ROWS_LIMIT],
            'choice.*' => ['integer', 'min:1'],
        ]);

        try {
            $viewer->assertNotPreview();
            $main = Product::query()->storefront()->find((int) $data['product_id'])
                ?? throw new SalesException(__('storefront_sales.add.not_found'));

            $companion = Product::query()->storefront()->find((int) $data['companion_id'])
                ?? throw new SalesException(__('discounts.together.not_offered'));

            // A companion that needs a choice is bought on its own page.
            if ($companion->has_variants || $companion->bundle_has_choice) {
                throw new SalesException(__('discounts.together.needs_choice', ['name' => $companion->name]));
            }

            $variantId = isset($data['variant_id']) ? (int) $data['variant_id'] : null;
            $variant = null;

            if ($main->has_variants) {
                $inCart = $variantId ?? (int) $carts->visitorItems($request)?->where('cart_items.product_id', $main->id)->orderBy('cart_items.id')->value('cart_items.variant_id');
                $variant = ProductVariant::query()->where('product_id', $main->id)->where('is_active', true)->find($inCart)
                    ?? throw new SalesException(__('variant_storefront.errors.required', ['name' => $main->name]));
                $variant->setRelation('product', $main);
            }

            $choice = BundleChoice::fromInput($data['choice'] ?? null);

            // BT-05: only the pair the card would offer now. A companion that merely ran out is told so.
            if (! $offers->cardOffers($main, $variant, $companion, $request, $choice)) {
                $offered = isset($offers->offered($main)[$companion->id]);

                throw new SalesException($offered && $availability->actionsFor($companion)->cartKind($settings->reservation_via_cart) === null
                    ? __('sales.cart.out_of_stock', ['name' => $companion->name])
                    : __('discounts.together.not_offered'));
            }

            $items = $carts->addTogether($carts->getOrCreate($request), $main, $companion, $variant->id ?? $variantId, $choice);
        } catch (SalesException $e) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->with('cart_error', $e->getMessage());
        }

        // AN-06: one «add» product per row that got something.
        $units = [];

        if ($metrika->tracksEcommerce()) {
            foreach ($items as $item) {
                $product = (int) $item->product_id === (int) $main->id ? $main : $companion;
                $units[] = $events->cartUnit($product, $item->variant_id === null ? null : ProductVariant::query()->find($item->variant_id), $item->qty, $item->addedQty);
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => __('storefront_sales.toast.added'), ...($units === [] ? [] : ['ecommerce_list' => $units])]);
        }

        if ($units !== []) {
            $request->session()->flash(EcommercePayload::FLASH_ADD, EcommercePayload::encode($events->addMany($units)));
        }

        return back()->with('cart_flash', __('storefront_sales.toast.added'));
    }
}
