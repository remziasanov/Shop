<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Exceptions\SalesException;
use App\Http\Controllers\Controller;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Analytics\EcommercePayload;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Cart\CartService;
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
    public function show(): View
    {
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
        ]);

        try {
            $viewer->assertNotPreview();
            $product = Product::query()->storefront()->find((int) $data['product_id'])
                ?? throw new SalesException(__('storefront_sales.add.not_found'));
            $cart = $carts->getOrCreate($request);
            $variantId = isset($data['variant_id']) ? (int) $data['variant_id'] : null;
            // AN-06: the quantity of the row before the add, only while Metrika e-commerce is on.
            $before = $metrika->tracksEcommerce()
                ? (int) CartItem::query()->where('cart_id', $cart->id)->where('product_id', $product->id)->where('variant_key', $variantId ?? 0)->value('qty')
                : null;
            $item = $carts->add($cart, $product, (int) ($data['qty'] ?? 1), $variantId);
        } catch (SalesException $e) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->with('cart_error', $e->getMessage());
        }

        // AN-06: what really got into the cart.
        $added = $before === null ? 0 : $item->qty - $before;
        $unit = $added > 0
            ? $events->cartUnit($product, $item->variant_id === null ? null : ProductVariant::query()->find($item->variant_id), $item->qty, $added)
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
}
