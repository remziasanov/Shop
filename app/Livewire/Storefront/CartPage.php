<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\OrderChannel;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\Concerns\HandlesPromoCode;
use App\Livewire\Storefront\Concerns\RequiresOpenShop;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Analytics\EcommercePayload;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Cart\CartService;
use App\Services\Cart\CartSummary;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyHints;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Orders\OrderChannelResolver;
use App\Settings\CatalogSettings;
use App\Support\QtyLimit;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Component;

/**
 * Cart page (SF-42, SF-43): items at current prices, quantity change (debounced), removal, the price-change
 * notice and the minimum order amount. Prices are never taken from the browser.
 */
class CartPage extends Component
{
    use HandlesPromoCode;
    use RequiresOpenShop;

    /** @var array<int|string, int|string> «product id_variant key» => quantity typed by the visitor (VR-12: a variant is a row of its own) */
    public array $qtys = [];

    /** MB-23, DS-17: `pwa` in the installed app; set by the page only when a rule is limited to that channel. */
    public string $channel = 'web';

    protected function pricingChannel(): OrderChannel
    {
        return app(OrderChannelResolver::class)->resolve($this->channel);
    }

    public function updatedQtys(mixed $value, string $key): void
    {
        $this->resetErrorBag();
        $cart = app(CartService::class)->current(request());

        if ($cart === null || $value === '' || $value === null) {
            return;
        }

        // A line with a choice is keyed «i{id}»: two lines of one bundle share the product and the variant key.
        if (str_starts_with($key, 'i')) {
            $this->updateLine($cart, (int) substr($key, 1), QtyLimit::clamp((int) $value));

            return;
        }

        try {
            [$productId, $variantKey] = array_map('intval', explode('_', $key) + [1 => '0']);
            $before = $this->trackedQty($cart, $productId, $variantKey);
            $item = app(CartService::class)->update($cart, $productId, QtyLimit::clamp((int) $value), $variantKey > 0 ? $variantKey : null);
            $this->track($productId, $variantKey, $before, $item !== null ? $item->qty : 0);
        } catch (SalesException $e) {
            $this->addError('cart', $e->getMessage());
        }

        $this->dispatch('cart-updated');
    }

    private function updateLine(Cart $cart, int $itemId, int $qty): void
    {
        $carts = app(CartService::class);

        try {
            $row = $carts->item($cart, $itemId);
            $item = $carts->updateItem($cart, $itemId, $qty);

            if ($row !== null) {
                $this->track($row->product_id, 0, app(MetrikaConfig::class)->tracksEcommerce() ? $row->qty : null, $item !== null ? $item->qty : 0);
            }
        } catch (SalesException $e) {
            $this->addError('cart', $e->getMessage());
        }

        $this->dispatch('cart-updated');
    }

    /** Removes a line addressed by its id (a line of a bundle with a choice); only a line of the visitor's own cart. */
    public function removeLine(int $itemId): void
    {
        $this->resetErrorBag();
        $carts = app(CartService::class);
        $cart = $carts->current(request());

        try {
            if ($cart !== null && ($row = $carts->item($cart, $itemId)) !== null) {
                $carts->removeItem($cart, $itemId);
                $this->track($row->product_id, 0, app(MetrikaConfig::class)->tracksEcommerce() ? $row->qty : null, 0);
            }
        } catch (SalesException $e) {
            $this->addError('cart', $e->getMessage());

            return;
        }

        $this->dispatch('cart-updated');
    }

    public function remove(int $productId, int $variantKey = 0): void
    {
        $this->resetErrorBag();
        $cart = app(CartService::class)->current(request());

        try {
            if ($cart !== null) {
                $before = $this->trackedQty($cart, $productId, $variantKey);
                app(CartService::class)->remove($cart, $productId, $variantKey > 0 ? $variantKey : null);
                $this->track($productId, $variantKey, $before, 0);
            }
        } catch (SalesException $e) {
            $this->addError('cart', $e->getMessage());

            return;
        }

        $this->dispatch('cart-updated');
    }

    /**
     * The quantity of a row before a change, only while Metrika e-commerce is on.
     */
    private function trackedQty(Cart $cart, int $productId, int $variantKey): ?int
    {
        if (! app(MetrikaConfig::class)->tracksEcommerce()) {
            return null;
        }

        return app(CartService::class)->quantityOf($cart, $productId, $variantKey);
    }

    /**
     * AN-06: `add` or `remove` for the difference the customer made. The automatic cut to the stock sends nothing.
     */
    private function track(int $productId, int $variantKey, ?int $before, int $after): void
    {
        if ($before === null || $before === $after) {
            return;
        }

        $product = Product::withTrashed()->find($productId);

        if ($product !== null) {
            $variant = $variantKey > 0 ? ProductVariant::withTrashed()->find($variantKey) : null;
            $rowQty = $after > 0 ? $after : $before;
            $this->dispatch('shop-ec', payload: [
                'action' => $after > $before ? 'add' : 'remove',
                'product' => app(EcommercePayload::class)->cartUnit($product, $variant, $rowQty, abs($after - $before)),
            ]);
        }
    }

    /**
     * «Понятно» on the price-change notice (PR-07).
     */
    public function acknowledge(): void
    {
        $cart = app(CartService::class)->current(request());

        if ($cart !== null) {
            app(CartService::class)->acknowledgePrices($cart);
        }
    }

    /**
     * «Уменьшить до доступного» (MR-07): the rows a reservation was short of at the last checkout attempt are cut to the stock.
     */
    public function reduceShortages(): void
    {
        $this->resetErrorBag();
        $cart = app(CartService::class)->current(request());
        $ids = array_values(array_filter(array_map('intval', (array) session('cart_shortages', []))));

        try {
            if ($cart !== null && $ids !== []) {
                app(CartService::class)->reduceToAvailable($cart, $ids);
            }
        } catch (SalesException $e) {
            $this->addError('cart', $e->getMessage());

            return;
        }

        session()->forget('cart_shortages');
        $this->dispatch('cart-updated');
    }

    public function render(CartService $carts): View
    {
        $cart = $carts->current(request());
        $summary = $cart !== null ? $carts->summary($cart) : new CartSummary([], 0, [], 0, 0, false, false);

        $products = [];

        foreach ($summary->lines as $line) {
            if ($line->product !== null) {
                $products[] = $line->product;
            }
        }

        (new Collection($products))->load('mainImage');

        $this->qtys = [];

        foreach ($summary->lines as $line) {
            $key = $line->item->bundle_choice === '' ? $line->item->product_id.'_'.$line->item->variant_key : 'i'.$line->item->id;
            $this->qtys[$key] = $line->qty;
        }

        $shortIds = array_map('intval', (array) session('cart_shortages', []));
        $shortLines = array_values(array_filter(
            $summary->lines,
            fn ($line): bool => in_array($line->item->id, $shortIds, true) && $line->maxReserveQty !== null && $line->qty > $line->maxReserveQty,
        ));

        // RL-06: the products of the positions in their order; the block below is re-mounted only when the set changes.
        $cartProductIds = array_map(fn ($line): int => (int) $line->item->product_id, $summary->lines);

        // PM-13: the promo code of the cart (the cookie code of a promo link is tried first, PM-23).
        $promo = $this->promoState($cart, $summary);

        return view('livewire.storefront.cart-page', [
            'summary' => $summary,
            'cartProductIds' => $cartProductIds,
            'relatedKey' => $cartProductIds !== [] && app(CatalogSettings::class)->cart_related_enabled
                ? 'cart-related-'.md5(implode(',', array_unique($cartProductIds)))
                : null,
            'shortLines' => $shortLines,
            'checkoutLabel' => match (true) {
                $summary->hasReservation && $summary->hasOrder => __('storefront_sales.cart.checkout_both'),
                $summary->hasReservation && ! $summary->hasFlexible => __('storefront_sales.cart.checkout_reserve'),
                default => __('storefront_sales.cart.checkout'),
            },
            'promo' => $promo,
            'pointsHints' => $this->pointsHints($summary, $promo),
            'changedReasons' => session('cart_changed', []),
            // CA-01, CG-12: a visitor who must sign in first gets a sign-in link instead of the checkout button.
            'mustSignIn' => ! app(ViewerContext::class)->mayOrder(),
        ]);
    }

    /**
     * LP-11, LP-29: «можно списать до N» and «будет начислено N»; nothing, and no query, while the hints are off.
     *
     * @param  array<string, mixed>  $promo
     * @return list<string>
     */
    private function pointsHints(CartSummary $summary, array $promo): array
    {
        $viewer = app(ViewerContext::class);
        $customer = $viewer->customer();

        if ($summary->isEmpty() || $customer === null || ! app(LoyaltyFeatures::class)->hints()) {
            return [];
        }

        $rests = app(LoyaltyPayments::class)->cartRests($summary, $promo['pricing']);
        $offer = app(LoyaltyPayments::class)->offer($customer, $viewer->group(), $rests, $promo['discount']);

        return array_values(array_filter([
            $offer !== null && $offer['max'] > 0 ? __('loyalty.box.cart_hint', ['max' => $offer['max']]) : null,
            app(LoyaltyHints::class)->estimate($customer, $viewer->group(), array_sum($rests)),
        ]));
    }
}
