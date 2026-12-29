<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\CartLineKind;
use App\Enums\CheckoutChoice;
use App\Exceptions\SalesException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleCartLine;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundlePart;
use App\Services\Bundles\BundlePricer;
use App\Services\Bundles\BundleQuote;
use App\Services\Bundles\CartDemand;
use App\Services\Catalog\CategoryTree;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Pricing\Priceable;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\ResolvedPrice;
use App\Services\Promo\PromoLine;
use App\Services\Sales\AvailabilityService;
use App\Services\Sales\CheckoutMethods;
use App\Services\Stock\Stockable;
use App\Services\Variants\VariantLabel;
use App\Settings\SalesSettings;
use App\Support\Money;
use App\Support\QtyLimit;
use App\Support\StorefrontCookie;
use App\Support\TelegramMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Guest cart (SF-40…43, D-047): identified by the `cart` cookie (UUID, 30 days), created lazily on the first add.
 * Every add / update re-checks the sales mode, visibility and stock on the server (SF-41).
 */
final class CartService
{
    public const COOKIE = 'cart';

    public const COOKIE_MINUTES = 60 * 24 * 30;

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly CheckoutMethods $methods,
        private readonly DeliveryPricing $pricing,
        private readonly CategoryTree $tree,
        private readonly SalesSettings $settings,
        private readonly ViewerContext $viewer,
        private readonly VariantLabel $labels,
        private readonly PriceResolver $resolver,
        private readonly BundleAvailability $bundles,
        private readonly BundleFeatures $bundleFeatures,
        private readonly BundlePricer $bundlePricer,
        private readonly CartDemand $demand,
        private readonly BundleChoice $bundleChoice,
    ) {}

    /**
     * The visitor's cart or null when they have none yet. A signed-in customer has one cart bound to the account
     * (CA-15); a guest's cart is found by the cookie and is never a customer cart.
     */
    public function current(Request $request): ?Cart
    {
        $customer = $this->viewer->customer();

        if ($customer !== null) {
            return Cart::query()->where('customer_id', $customer->id)->first();
        }

        // TM-10: in the Telegram mode the guest cart belongs to the Telegram account, not only to the cookie.
        $accountId = TelegramMode::accountId();

        if ($accountId !== null) {
            return $this->telegramCart($request, $accountId);
        }

        $token = $request->cookie(self::COOKIE);

        if (! is_string($token) || ! Str::isUuid($token)) {
            return null;
        }

        return Cart::query()->where('token', $token)->whereNull('customer_id')->first();
    }

    /**
     * The guest cart of a Telegram account (TM-10). A cart of the cookie that no account owns yet (the visitor added
     * products before the Mini App knew them) is adopted by the account.
     */
    private function telegramCart(Request $request, int $accountId): ?Cart
    {
        $cart = Cart::query()->where('telegram_account_id', $accountId)->whereNull('customer_id')->first();

        if ($cart !== null) {
            return $cart;
        }

        $token = $request->cookie(self::COOKIE);

        if (! is_string($token) || ! Str::isUuid($token)) {
            return null;
        }

        $cart = Cart::query()->where('token', $token)->whereNull('customer_id')->whereNull('telegram_account_id')->first();

        if ($cart !== null) {
            $cart->forceFill(['telegram_account_id' => $accountId])->save();
        }

        return $cart;
    }

    /**
     * The visitor's cart, created on demand; for a guest it queues the cookie (refreshing its 30 days) on the
     * response. The cart of a customer is addressed by the account, so no cookie is set for it.
     */
    public function getOrCreate(Request $request): Cart
    {
        $customer = $this->viewer->customer();

        if ($customer !== null) {
            return $this->customerCart($customer);
        }

        $cart = $this->current($request) ?? Cart::query()->create(['token' => (string) Str::uuid(), 'telegram_account_id' => TelegramMode::accountId()]);

        // TM-03: one factory for every storefront cookie (SameSite=None; Secure; Partitioned in the Telegram mode).
        Cookie::queue(StorefrontCookie::make(self::COOKIE, $cart->token, self::COOKIE_MINUTES, true, app()->isProduction() || (bool) config('session.secure'), $request));

        return $cart;
    }

    /**
     * Adds a product (or increases its quantity). The quantity is limited to the available stock (when the
     * product is tracked and «под заказ» is off); the original `price_at_add` of an existing row is kept so that
     * a price change stays visible. A card with variants needs the variant (VR-12): it must belong to the card and be
     * active, the price and the stock are those of the variant. A bundle with choosable rows needs `$choice` (BN-64):
     * one allowed variant per row; each choice is a line of its own.
     *
     * @param  array<int, int>  $choice  variant id by the card id of a choosable row
     *
     * @throws SalesException
     */
    public function add(Cart $cart, Product $product, int $qty = 1, ?int $variantId = null, array $choice = []): CartItem
    {
        $this->viewer->assertNotPreview();

        if ($qty < 1) {
            throw new SalesException(__('sales.cart.qty_invalid'));
        }

        $qty = min($qty, QtyLimit::MAX);

        return DB::transaction(function () use ($cart, $product, $qty, $variantId, $choice): CartItem {
            // Lock order is cart, product, variant, the same as in checkout (no deadlock between "add" and "checkout").
            $this->lockCart($cart);

            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();
            $unit = $locked !== null ? $this->lockUnit($locked, $variantId, choice: $choice) : null;
            $actions = $unit !== null && $this->isVisible($locked) ? $this->availability->actionsFor($unit) : null;
            // MR-01: the row kind decides (reservation products only while the setting is on); inquiry / showcase never.
            $kind = $actions?->cartKind($this->settings->reservation_via_cart);

            if ($locked === null || $unit === null || $actions === null || $kind === null) {
                throw new SalesException(__($actions !== null && $actions->outOfStock ? 'sales.cart.out_of_stock' : 'sales.cart.not_available', ['name' => $unit?->stockName() ?? $product->name]));
            }

            $line = BundleChoice::canonical($choice);

            if (strlen($line) > BundleChoice::MAX_LENGTH) {
                throw new SalesException(__('bundles.choice.unavailable'));
            }

            $item = $this->itemOf($cart, $locked->id, $unit->stockVariantId(), $line);
            $before = $item->qty ?? 0;
            $total = min($qty + $before, QtyLimit::MAX);
            $limit = $actions->cartMaxQty($kind);

            if ($limit !== null) {
                $total = min($total, $limit);
            }

            // GP-11: the unit price of the row follows the quantity (tiers of the viewer's group).
            $priced = $this->priceOf($unit, $total);

            if ($item === null) {
                $item = new CartItem([
                    'cart_id' => $cart->id,
                    'product_id' => $locked->id,
                    'variant_id' => $unit->stockVariantId(),
                    'qty' => $total,
                    'price_at_add' => Money::toRubles($priced->unitPrice),
                ]);
                // Not mass assignable: only the checked choice reaches it.
                $item->forceFill(['bundle_choice' => $line])->save();
            } else {
                $this->moveQty($item, $unit, $total);
                $item->save();
            }

            $cart->touch();
            $item->addedQty = $total - $before;

            return $item;
        });
    }

    /**
     * BT-05: «Добавить оба»: the main product (its chosen variant, or the choice of a bundle) once, when the cart has
     * none of it yet, and one companion. Both rows pass the checks of {@see add()} in one transaction: when either
     * fails, neither is added.
     *
     * @param  array<int, int>  $choice  BN-72: of a main bundle with choosable rows
     * @return list<CartItem> the rows something was added to, with `addedQty`
     *
     * @throws SalesException
     */
    public function addTogether(Cart $cart, Product $main, Product $companion, ?int $variantId = null, array $choice = []): array
    {
        $this->viewer->assertNotPreview();

        return DB::transaction(function () use ($cart, $main, $companion, $variantId, $choice): array {
            $this->lockCart($cart);
            // D-129: both cards are locked in one ascending query before any variant, as at checkout.
            Product::query()->whereKey([$main->id, $companion->id])->orderBy('id')->lockForUpdate()->get(['id']);

            $added = [];

            // The chosen variant counts, not the card: another variant in the cart may get no discount.
            if (! CartItem::query()->where('cart_id', $cart->id)->where('product_id', $main->id)->where('variant_key', $variantId ?? 0)
                // BN-72: of a bundle with a choice, «already there» means with the same choice.
                ->when($main->bundle_has_choice, fn ($query) => $query->where('bundle_choice', BundleChoice::canonical($choice)))->exists()) {
                $added[] = $this->add($cart, $main, 1, $variantId, $choice);
            }

            $added[] = $this->add($cart, $companion);

            foreach ($added as $item) {
                if ($item->addedQty < 1) {
                    throw new SalesException(__('discounts.together.no_more', ['name' => (int) $item->product_id === (int) $main->id ? $main->name : $companion->name]));
                }
            }

            return $added;
        });
    }

    /**
     * The rows of the visitor's cart as a query to read from (the cart is not created or changed); null when the visitor
     * cannot have one, so nothing has to be asked.
     *
     * @return Builder<CartItem>|null
     */
    public function visitorItems(Request $request): ?Builder
    {
        $customer = $this->viewer->customer();
        $accountId = TelegramMode::accountId();
        $token = $request->cookie(self::COOKIE);
        $token = is_string($token) && Str::isUuid($token) ? $token : null;

        if ($customer === null && $accountId === null && $token === null) {
            return null;
        }

        $query = CartItem::query()->join('carts', 'carts.id', '=', 'cart_items.cart_id');

        return match (true) {
            $customer !== null => $query->where('carts.customer_id', $customer->id),
            $accountId !== null => $query->whereNull('carts.customer_id')->where('carts.telegram_account_id', $accountId),
            default => $query->whereNull('carts.customer_id')->where('carts.token', $token),
        };
    }

    /**
     * The quantity of a row, 0 when the cart has none.
     */
    public function quantityOf(Cart $cart, int $productId, int $variantKey = 0): int
    {
        return (int) ($this->itemOf($cart, $productId, $variantKey)->qty ?? 0);
    }

    /**
     * A line of this cart by its id (two lines of one bundle differ by their choice only), null when it has none.
     */
    public function item(Cart $cart, int $itemId): ?CartItem
    {
        return CartItem::query()->where('cart_id', $cart->id)->whereKey($itemId)->first();
    }

    /**
     * The row of a product (or one of its variants, or one choice of a bundle) in the cart.
     */
    private function itemOf(Cart $cart, int $productId, ?int $variantId, string $choice = ''): ?CartItem
    {
        return CartItem::query()
            ->where('cart_id', $cart->id)
            ->where('product_id', $productId)
            ->where('variant_key', $variantId ?? 0)
            ->where('bundle_choice', $choice)
            ->first();
    }

    /**
     * The unit that is sold under the locked card: the card itself, or its locked active variant (VR-12, VR-13). Null
     * when a card with variants gets no variant (or one of another card, inactive or deleted) and when a card without
     * variants gets one.
     *
     * @param  array<int, int>  $choice
     */
    private function lockUnit(Product $locked, ?int $variantId, bool $lock = true, array $choice = []): ?Stockable
    {
        if (! $locked->has_variants) {
            // BN-12: a bundle is sold by what can be assembled now.
            $quote = $this->bundles->hydrateAll([$locked])[$locked->id] ?? null;

            if ($variantId !== null) {
                return null;
            }

            return $this->chosenCard($locked, $quote, $choice);
        }

        if ($choice !== []) {
            throw new SalesException(__('bundles.choice.unavailable'));
        }

        if ($variantId === null) {
            throw new SalesException(__('variant_storefront.errors.required', ['name' => $locked->name]));
        }

        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->where('product_id', $locked->id)
            ->where('is_active', true)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($variant === null) {
            throw new SalesException(__('variant_storefront.errors.unavailable', ['name' => $locked->name]));
        }

        return $variant->setRelation('product', $locked);
    }

    /**
     * BN-60 (b), BN-64: the card a line with this choice sells: itself, or a copy with the figures of the chosen variants.
     *
     * @param  array<int, int>  $choice
     *
     * @throws SalesException a choice the composition does not accept
     */
    private function chosenCard(Product $locked, ?BundleQuote $quote, array $choice): Product
    {
        $parts = $quote === null ? [] : $quote->parts;

        if ($choice === [] && BundleChoice::open($parts) === []) {
            return $locked;
        }

        // A broken bundle (the choice switched off included) is refused by the availability of the card itself.
        if ($quote?->issue !== null) {
            return $locked;
        }

        $resolved = $this->bundleChoice->resolve($parts, $choice)
            ?? throw new SalesException($this->bundleChoice->refusal($parts, $choice));

        if (! $this->bundleChoice->isOpenTo($parts, $this->isVisible(...))) {
            throw new SalesException(__('bundles.cart.unavailable'));
        }

        return $this->bundleChoice->card($locked, $resolved);
    }

    /**
     * Sets the quantity of a row; zero or less removes it. Limited by the available stock.
     *
     * @throws SalesException
     */
    public function update(Cart $cart, int $productId, int $qty, ?int $variantId = null): ?CartItem
    {
        $this->viewer->assertNotPreview();

        if ($qty < 1) {
            $this->remove($cart, $productId, $variantId);

            return null;
        }

        $qty = min($qty, QtyLimit::MAX);

        return DB::transaction(function () use ($cart, $productId, $qty, $variantId): CartItem {
            $this->lockCart($cart);

            $item = $this->itemOf($cart, $productId, $variantId)
                ?? throw new SalesException(__('sales.cart.not_in_cart'));

            return $this->requantify($cart, $item, $qty);
        });
    }

    /**
     * {@see update()} of a line addressed by its id.
     *
     * @throws SalesException
     */
    public function updateItem(Cart $cart, int $itemId, int $qty): ?CartItem
    {
        $this->viewer->assertNotPreview();

        if ($qty < 1) {
            $this->removeItem($cart, $itemId);

            return null;
        }

        $qty = min($qty, QtyLimit::MAX);

        return DB::transaction(function () use ($cart, $itemId, $qty): CartItem {
            $this->lockCart($cart);

            $item = $this->item($cart, $itemId) ?? throw new SalesException(__('sales.cart.not_in_cart'));

            return $this->requantify($cart, $item, $qty);
        });
    }

    /**
     * The locked part of a quantity change.
     *
     * @throws SalesException
     */
    private function requantify(Cart $cart, CartItem $item, int $qty): CartItem
    {
        $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
        $unit = $product !== null ? $this->lockUnit($product, $item->variant_id, choice: BundleChoice::parse($item->bundle_choice)) : null;
        $actions = $unit !== null && $this->isVisible($product) ? $this->availability->actionsFor($unit) : null;
        $kind = $actions?->cartKind($this->settings->reservation_via_cart);

        if ($product === null || $unit === null || $actions === null || $kind === null) {
            throw new SalesException(__($actions !== null && $actions->outOfStock ? 'sales.cart.out_of_stock' : 'sales.cart.not_available', ['name' => $unit?->stockName() ?? $product->name ?? '']));
        }

        $limit = $actions->cartMaxQty($kind);
        $this->moveQty($item, $unit, $limit !== null ? min($qty, $limit) : $qty);
        $item->save();
        $cart->touch();

        return $item;
    }

    /**
     * The price of one unit for the viewer's customer group and a quantity (GP-03, GP-11).
     */
    private function priceOf(Stockable $unit, int $qty, ?PriceBook $book = null): ResolvedPrice
    {
        return $this->resolver->resolve($this->priceable($unit), $this->viewer->group(), $qty, $book);
    }

    private function priceable(Stockable $unit): Priceable
    {
        return $unit instanceof Priceable ? $unit : throw new SalesException(__('sales.cart.not_available', ['name' => $unit->stockName()]));
    }

    /**
     * Sets the quantity of a row. A change of the quantity that moves the unit price over a tier boundary is the
     * customer's own doing, not a price change of the shop: `price_at_add` is shifted by the tier difference (the unit
     * price at the new quantity minus the one at the old quantity), so no «цена изменилась» notice appears for the
     * crossing itself, while a change of the shop's price made in between stays visible (SF-42).
     */
    private function moveQty(CartItem $item, Stockable $unit, int $qty): void
    {
        $book = $this->resolver->preload([$this->priceable($unit)], $this->viewer->group());
        $before = $this->priceOf($unit, $item->qty, $book)->unitPrice;
        $after = $this->priceOf($unit, $qty, $book)->unitPrice;

        if ($before !== $after) {
            $item->price_at_add = Money::toRubles(max(0, Money::fromRubles($item->price_at_add) + $after - $before));
        }

        $item->qty = $qty;
    }

    /**
     * First lock of every cart-changing transaction (OrderService::checkout() locks the cart before the products too).
     *
     * @throws SalesException when the cart no longer exists (it was checked out and removed meanwhile)
     */
    private function lockCart(Cart $cart): void
    {
        if (Cart::query()->whereKey($cart->id)->lockForUpdate()->first() === null) {
            throw new SalesException(__('sales.cart.gone'));
        }
    }

    /**
     * @throws SalesException in the staff preview «как группа» (CG-18)
     */
    public function remove(Cart $cart, int $productId, ?int $variantId = null): void
    {
        $this->viewer->assertNotPreview();

        CartItem::query()->where('cart_id', $cart->id)->where('product_id', $productId)->where('variant_key', $variantId ?? 0)->where('bundle_choice', '')->delete();
        $cart->touch();
    }

    /**
     * @throws SalesException in the staff preview «как группа» (CG-18)
     */
    public function removeItem(Cart $cart, int $itemId): void
    {
        $this->viewer->assertNotPreview();

        CartItem::query()->where('cart_id', $cart->id)->whereKey($itemId)->delete();
        $cart->touch();
    }

    /**
     * Header counter: total quantity of items.
     */
    public function count(Cart $cart): int
    {
        return (int) CartItem::query()->where('cart_id', $cart->id)->sum('qty');
    }

    /**
     * Header counter for the visitor's cart (one query; 0 without a cart cookie).
     */
    public function countForRequest(Request $request): int
    {
        $customer = $this->viewer->customer();

        if ($customer !== null) {
            return (int) CartItem::query()
                ->join('carts', 'carts.id', '=', 'cart_items.cart_id')
                ->where('carts.customer_id', $customer->id)
                ->sum('cart_items.qty');
        }

        $accountId = TelegramMode::accountId();

        if ($accountId !== null) {
            $cart = $this->telegramCart($request, $accountId);

            return $cart === null ? 0 : $this->count($cart);
        }

        $token = $request->cookie(self::COOKIE);

        if (! is_string($token) || ! Str::isUuid($token)) {
            return 0;
        }

        return (int) CartItem::query()
            ->join('carts', 'carts.id', '=', 'cart_items.cart_id')
            ->where('carts.token', $token)
            ->whereNull('carts.customer_id')
            ->sum('cart_items.qty');
    }

    /**
     * «Повторить заказ» (CA-13): every position of the request goes through {@see add()} again, so the product, its
     * sales mode, availability, stock limit and the current price for the customer's group are decided now. Positions
     * that cannot be added are skipped and listed in the report.
     */
    public function addFromOrder(Cart $cart, Order $order): ReorderReport
    {
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $added = 0;
        $skipped = [];

        foreach ($items as $item) {
            $product = $item->product_id !== null ? Product::query()->find($item->product_id) : null;

            try {
                if ($product === null) {
                    throw new SalesException(__('sales.cart.not_available', ['name' => $item->name]));
                }

                // CA-13, BN-64: the choice of the order line; one the composition no longer accepts skips the line.
                $this->add($cart, $product, $item->qty, $item->variant_id, BundleChoice::parse($item->bundle_choice));
                $added++;
            } catch (SalesException) {
                $skipped[] = $item->name;
            }
        }

        return new ReorderReport($added, $items->count(), $skipped);
    }

    /**
     * The cart of a customer, created on demand. A parallel request may create it first (unique `customer_id`): the
     * loser reads the winner's cart.
     */
    private function customerCart(Customer $customer): Cart
    {
        $cart = Cart::query()->where('customer_id', $customer->id)->first();

        if ($cart !== null) {
            return $cart;
        }

        try {
            $cart = new Cart(['token' => (string) Str::uuid()]);
            $cart->customer_id = $customer->id;
            $cart->customer_company_id = $customer->in_companies ? app(CompanyAccess::class)->acting($customer)?->companyId : null;
            $cart->save();

            return $cart;
        } catch (UniqueConstraintViolationException) {
            return Cart::query()->where('customer_id', $customer->id)->firstOrFail();
        }
    }

    /**
     * "Understood" on the price-change notice: current prices become the reference prices (PR-07).
     */
    public function acknowledgePrices(Cart $cart): void
    {
        $items = $cart->items()->with(['product', 'variant'])->get();
        $book = $this->bookOf($items);

        foreach ($items as $item) {
            $unit = $item->variant_id !== null ? $item->variant : $item->product;

            if ($unit === null) {
                continue;
            }

            $current = $this->resolver->resolve($unit, $this->viewer->group(), $item->qty, $book)->unitPrice;

            if (Money::fromRubles($item->price_at_add) !== $current) {
                $item->price_at_add = Money::toRubles($current);
                $item->save();
            }
        }
    }

    /**
     * BN-64: the rows of bundles that need a choice: the chosen variants, or why the choice is not accepted. A row with a
     * valid choice gets its own copy of the card with the figures of those variants. Empty (and nothing to do) without
     * choosable rows.
     *
     * @param  iterable<CartItem>  $items  with `product` loaded
     * @param  array<int, BundleQuote>  $quotes
     * @return array<int, array{parts: list<BundlePart>|null, issue: string|null, again: bool}> by row id
     */
    private function chosenRows(iterable $items, array $quotes): array
    {
        $rows = [];

        foreach ($items as $item) {
            $product = $item->product;
            $quote = $product === null ? null : ($quotes[$product->id] ?? null);

            if ($quote === null || ($item->bundle_choice === '' && BundleChoice::open($quote->parts) === [])) {
                continue;
            }

            $choice = BundleChoice::parse($item->bundle_choice);
            $resolved = $quote->issue === null ? $this->bundleChoice->resolve($quote->parts, $choice) : null;

            if ($resolved === null || ! $this->bundleChoice->isOpenTo($quote->parts, $this->isVisible(...))) {
                $invalid = $quote->issue === null && $resolved === null;
                $rows[$item->id] = ['parts' => null, 'issue' => __($invalid ? 'bundles.choice.unavailable' : 'bundles.cart.unavailable'), 'again' => $invalid];

                continue;
            }

            $item->setRelation('product', $this->bundleChoice->card($product, $resolved));
            $rows[$item->id] = ['parts' => $resolved, 'issue' => null, 'again' => false];
        }

        return $rows;
    }

    /**
     * The group prices of all rows of the cart in one load (GP-03).
     *
     * @param  iterable<CartItem>  $items  with `product` and `variant` loaded
     * @param  array<int, BundleQuote>  $quotes  the components of bundle rows are priced in the same load
     * @param  array<int, array{parts: list<BundlePart>|null, issue: string|null, again: bool}>  $chosen
     */
    private function bookOf(iterable $items, array $quotes = [], array $chosen = []): PriceBook
    {
        $units = array_values($this->bundles->units($quotes));

        foreach ($chosen as $row) {
            foreach ($row['parts'] ?? [] as $part) {
                if ($part->unit() !== null) {
                    $units[] = $part->unit();
                }
            }
        }

        foreach ($items as $item) {
            if ($item->product !== null) {
                $units[] = $item->product;
            }

            if ($item->variant !== null) {
                $units[] = $item->variant;
            }
        }

        return $this->resolver->preload($units, $this->viewer->group());
    }

    /**
     * Everything the cart page needs (SF-42, SF-43, SF-45).
     */
    public function summary(Cart $cart, CheckoutChoice $choice = CheckoutChoice::Order): CartSummary
    {
        $lines = [];
        $total = 0;
        $reservationTotal = 0;
        $changes = false;
        $items = $cart->items()->with(['product', 'variant'])->get();
        $labels = $this->labels->forMany($items->pluck('variant')->filter());
        // BN-12, BN-27: the compositions of all bundle rows in one go; nothing is read without one.
        $quotes = $this->bundles->hydrateAll($items->pluck('product')->filter()->unique('id')->values());
        $chosen = $this->chosenRows($items, $quotes);
        $book = $this->bookOf($items, $quotes, $chosen);
        $group = $this->viewer->group();

        foreach ($items as $item) {
            $product = $item->product;
            $variant = $item->variant;
            $label = $variant !== null ? ($labels[$variant->id] ?? null) : null;
            $atAdd = Money::fromRubles($item->price_at_add);
            // The unit that is sold: a variant must exist, be live and active, and belong to the card of the row.
            $brokenVariant = $item->variant_id !== null && ($variant === null || $variant->trashed() || ! $variant->is_active || (int) $variant->product_id !== (int) $item->product_id);
            $missingVariant = $item->variant_id === null && $product !== null && $product->has_variants;

            if ($product === null || ! $this->isVisible($product) || $brokenVariant || $missingVariant) {
                $lines[] = new CartLine($item, $product, $item->qty, $atAdd, $atAdd, 0, false, true, null, __('sales.cart.issue_unavailable'), $variant, $label);
                $changes = true;

                continue;
            }

            // BN-64: a choice the composition no longer accepts makes the line unavailable.
            if (isset($chosen[$item->id]) && $chosen[$item->id]['parts'] === null) {
                $lines[] = new CartLine($item, $product, $item->qty, $atAdd, $atAdd, 0, false, true, null, $chosen[$item->id]['issue'], $variant, $label, chooseAgain: $chosen[$item->id]['again']);
                $changes = true;

                continue;
            }

            $unit = $variant !== null ? $variant->setRelation('product', $product) : $product;
            $actions = $this->availability->actionsFor($unit);
            // GP-11: the price of the group for the current quantity of the row.
            $resolved = $this->resolver->resolve($unit, $group, $item->qty, $book);
            $current = $resolved->unitPrice;
            $priceChanged = $current !== $atAdd;
            // MR-02: the kind is resolved again on every load (the mode or the stock may have changed in the admin panel).
            $kind = $actions->cartKind($this->settings->reservation_via_cart);
            $unavailable = $kind === null;
            $limit = $actions->cartMaxQty($kind);
            $issue = null;

            if ($unavailable) {
                $issue = __($actions->outOfStock ? 'sales.cart.out_of_stock' : 'sales.cart.issue_unavailable', ['name' => $product->name]);
            } elseif ($limit !== null && $item->qty > $limit) {
                $issue = __('sales.cart.issue_exceeds', ['max' => $limit]);
            }

            $bundle = $product->isBundle() ? $this->bundleLine($chosen[$item->id]['parts'] ?? $quotes[$product->id]->parts, $book) : null;

            if ($bundle !== null && $product->bundle_issue !== null) {
                $issue = __('bundles.cart.unavailable');
            }

            $oldPrice = $bundle !== null && ! $resolved->isContract() ? $bundle->oldPrice($current, $this->bundleFeatures->countsAsDiscounted()) : PromoLine::oldPriceOf($resolved);
            $target = $kind?->target($choice);
            $lineTotal = $unavailable ? 0 : $current * $item->qty;

            if ($target === CheckoutChoice::Reservation) {
                $reservationTotal += $lineTotal;
            } else {
                $total += $lineTotal;
            }

            $changes = $changes || $priceChanged || $issue !== null;

            $lines[] = new CartLine($item, $product, $item->qty, $atAdd, $current, $lineTotal, $priceChanged, $unavailable, $limit, $issue, $variant, $label, $unavailable ? null : $this->resolver->tierHint($resolved, $item->qty), $resolved->source, $resolved->tierMinQty, $oldPrice, $kind, $target, $actions->maxReserveQty, $bundle);
        }

        $demandShortage = $quotes !== [] && $this->limitSharedUnits($lines);
        $changes = $changes || $demandShortage;

        $hasOrder = false;
        $hasReservation = false;
        $hasFlexible = false;

        foreach ($lines as $line) {
            $hasOrder = $hasOrder || $line->target === CheckoutChoice::Order;
            $hasReservation = $hasReservation || $line->target === CheckoutChoice::Reservation;
            $hasFlexible = $hasFlexible || $line->kind === CartLineKind::Flexible;
        }

        $deliveries = [];

        foreach ($this->methods->deliveries() as $method) {
            // A zones method has no price before the address is known (the checkout prices it).
            $price = $this->pricing->price($method, null, null, $total)->price;
            $deliveries[] = ['method' => $method, 'price' => $price, 'free' => $price === 0 && $method->price > 0];
        }

        // CG-08: the group's minimum replaces the shop-wide one.
        $min = $this->viewer->access()->minOrderAmount ?? $this->settings->min_order_amount;
        // MR-08: the minimum belongs to the order part; a reservation has none.
        $missing = $min > 0 && ($hasOrder || ! $hasReservation) ? max($min - $total, 0) : 0;

        return new CartSummary($lines, $total, $deliveries, $min, $missing, $changes, $lines !== [] && $missing === 0 && ! $demandShortage, $reservationTotal, $hasOrder, $hasReservation, $hasFlexible, $demandShortage);
    }

    /**
     * @param  list<BundlePart>  $parts
     */
    private function bundleLine(array $parts, ?PriceBook $book): BundleCartLine
    {
        $group = $this->viewer->group();
        $sum = 0;
        $prices = [];

        foreach ($parts as $part) {
            $unit = $part->unit();
            $price = $unit === null ? 0 : $this->resolver->resolve($unit, $group, 1, $book)->unitPrice;
            $prices[] = $price;
            $sum += $price * $part->qty;
        }

        return new BundleCartLine($parts, $prices, $sum, $this->bundlePricer->cost($parts));
    }

    /**
     * BN-28: a unit that is in the cart alone and in bundles; rows that do not fit get a warning and a lower limit.
     * With «под заказ» allowed only reservation rows are limited.
     *
     * @param  list<CartLine>  $lines  changed in place
     * @return bool whether any row is short
     */
    private function limitSharedUnits(array &$lines): bool
    {
        if (! $this->settings->stock_tracking) {
            return false;
        }

        $rows = [];
        $units = [];

        foreach ($lines as $line) {
            if ($line->unavailable || $line->product === null || ($this->settings->allow_backorder && $line->target !== CheckoutChoice::Reservation)) {
                continue;
            }

            if ($line->bundle !== null) {
                $uses = [];

                foreach ($line->bundle->parts as $part) {
                    $uses[$part->unitKey()] = $part->qty;
                    $unit = $part->unit();

                    if ($unit !== null) {
                        $units[$part->unitKey()] = $unit;
                    }
                }
            } else {
                $key = $line->variant !== null ? 'v:'.$line->variant->id : 'p:'.$line->product->id;
                $uses = [$key => 1];
                $units[$key] ??= $line->variant ?? $line->product;
            }

            $rows[] = ['id' => $line->item->id, 'qty' => $line->qty, 'uses' => $uses];
        }

        $tracked = [];

        foreach ($units as $key => $unit) {
            if ($unit->stock_qty !== null) {
                $tracked[$key] = ['available' => $unit->stock_qty - $unit->reserved_qty, 'name' => $unit->stockProduct()->name];
            }
        }

        $short = $this->demand->shortages($rows, $tracked);

        foreach ($lines as $index => $line) {
            if (isset($short[$line->item->id])) {
                $lines[$index] = $line->withShortage($short[$line->item->id]['limit'], __('bundles.cart.shared_shortage', ['name' => $short[$line->item->id]['unit']]));
            }
        }

        return $short !== [];
    }

    /**
     * «Уменьшить до доступного» (MR-07): the given rows are cut down to what a reservation can hold now (a row with
     * nothing available leaves the cart). Quantities are decided here, from the live stock, never taken from the browser.
     *
     * @param  list<int>  $itemIds  ids of the rows of this cart
     * @return int number of rows that were changed
     */
    public function reduceToAvailable(Cart $cart, array $itemIds): int
    {
        $this->viewer->assertNotPreview();

        return DB::transaction(function () use ($cart, $itemIds): int {
            $this->lockCart($cart);
            $changed = 0;

            foreach (CartItem::query()->where('cart_id', $cart->id)->whereIn('id', $itemIds)->orderBy('id')->get() as $item) {
                // No row locks here: this never writes stock and checkout re-checks it under its own ordered locks (19.5).
                $product = Product::query()->whereKey($item->product_id)->first();

                if ($product === null) {
                    continue;
                }

                try {
                    $unit = $this->lockUnit($product, $item->variant_id, false, BundleChoice::parse($item->bundle_choice));
                } catch (SalesException) {
                    continue;
                }

                $available = $this->settings->stock_tracking ? $unit?->availableQty() : null;

                if ($unit === null || $available === null || $available >= $item->qty) {
                    continue;
                }

                if ($available < 1) {
                    $item->delete();
                } else {
                    $this->moveQty($item, $unit, $available);
                    $item->save();
                }

                $changed++;
            }

            $cart->touch();

            return $changed;
        });
    }

    /**
     * Deletes carts untouched for N days (their items go with them); returns the number of carts removed.
     */
    /**
     * @param  ?float  $deadline  `microtime(true)` limit: deletes in chunks and stops when it is reached (the next run continues)
     */
    public function clearOld(int $days = 30, ?float $deadline = null): int
    {
        $threshold = now()->subDays($days);
        // A customer's cart lives three times longer than a guest's (CA-15): it is meant to wait for the next visit.
        $customerThreshold = now()->subDays($days * 3);
        $deleted = 0;

        do {
            $ids = Cart::query()
                ->where(function ($query) use ($threshold, $customerThreshold): void {
                    $query->where(fn ($guest) => $guest->whereNull('customer_id')->where('updated_at', '<', $threshold))
                        ->orWhere(fn ($own) => $own->whereNotNull('customer_id')->where('updated_at', '<', $customerThreshold));
                })
                ->orderBy('id')
                ->limit(1000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += Cart::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === 1000 && ($deadline === null || microtime(true) < $deadline));

        return $deleted;
    }

    private function isVisible(Product $product): bool
    {
        // CG-14: the category and section of the viewer's group are checked on every cart operation.
        return $product->is_active
            && $this->tree->isVisible($product->category_id)
            && $this->viewer->access()->canSeeProduct($product);
    }
}
