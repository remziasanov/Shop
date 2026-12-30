<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\CartLineKind;
use App\Enums\PriceDisplayMode;
use App\Enums\PriceSource;
use App\Enums\StockDisplay;
use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\Access\AccessSet;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Pricing\Priceable;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\ViewerPrice;
use App\Services\Pricing\ViewerPrices;
use App\Services\Sales\AvailabilityService;
use App\Services\Sales\ProductActions;
use App\Services\Stock\BackInStockEligibility;
use App\Services\Stock\Stockable;
use App\Services\Warehouse\LowStockThreshold;
use App\Settings\AppearanceSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Turns products into display data: prices (SF-31, SF-36), labels, availability (SF-32),
 * action buttons by sales mode (SF-15, 5.6) and images. Costs no queries when `mainImage` is eager loaded.
 */
final class ProductPresenter
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly SalesSettings $sales,
        private readonly AppearanceSettings $appearance,
        private readonly AgeRestrictionResolver $age,
        private readonly ViewerContext $viewer,
        private readonly ViewerPrices $prices,
        private readonly BackInStockEligibility $backInStock,
        private readonly CategoryTree $tree,
    ) {}

    /** @var array<int, true>|null bundles with a component in a category closed to everyone, read once */
    private ?array $closedBundles = null;

    /**
     * @param  iterable<Product>  $products
     * @param  array<int, int>  $variantLinks  product id => variant id the card should open (search by variant article, VR-21)
     * @param  PriceBook|null  $book  prices preloaded by {@see priceBook()} for these products (and possibly more)
     * @return list<ProductView>
     */
    public function many(iterable $products, bool $absolute = true, array $variantLinks = [], ?PriceBook $book = null): array
    {
        $products = is_array($products) ? $products : iterator_to_array($products, false);
        $group = $this->viewer->group();
        $ranges = [];

        // GP-09: the prices of the whole page are loaded at once; GP-20: a group that sees no prices costs no price query.
        if ($products !== [] && $this->viewer->access()->showsPrices()) {
            $book ??= $this->prices->preload($products, $group);
            $cards = [];

            foreach ($products as $product) {
                if ($product->has_variants) {
                    $cards[] = $product->id;
                }
            }

            $ranges = $this->prices->variantRanges($cards, $group, $book);
        }

        $views = [];

        foreach ($products as $product) {
            $views[] = $this->present($product, $absolute, null, $variantLinks[$product->id] ?? null, $book, $ranges);
        }

        return $views;
    }

    /**
     * The viewer's group prices of several products in one load (GP-09), for a page that presents them in more than one
     * call; null when the group sees no prices or has none of its own.
     *
     * @param  list<Priceable>  $products  products, and the variants a bundle is made of
     */
    public function priceBook(array $products): ?PriceBook
    {
        return $this->viewer->access()->showsPrices() ? $this->prices->preload($products, $this->viewer->group()) : null;
    }

    /**
     * @param  bool  $absolute  false gives a site-relative URL (for fragments cached across hosts, D-057)
     * @param  ProductVariant|null  $variant  product page: price, availability and buttons of this variant (VR-09); without
     *                                        it a card with variants shows «от X ₽», the aggregate availability and «Выбрать» (VR-08)
     * @param  int|null  $linkVariantId  the card URL gets `?variant=` (VR-10, VR-21)
     * @param  PriceBook|null  $book  the preloaded group prices of the page (GP-09); loaded for this one card when missing
     * @param  array<int, array{min: int, max: int}>|null  $ranges  group price range of cards with variants by card id; read for this card when missing
     * @param  int|null  $partsSum  BN-20: the viewer's sum of a bundle's components, 0 for none; null (a list) uses the
     *                              retail sum of the card where it may be shown
     */
    public function present(Product $product, bool $absolute = true, ?ProductVariant $variant = null, ?int $linkVariantId = null, ?PriceBook $book = null, ?array $ranges = null, ?int $partsSum = null, bool $onPage = false): ProductView
    {
        $access = $this->viewer->access();
        // CG-06: a group that sees no prices gets a replacement text; nothing price-related is rendered.
        $priceHidden = ! $access->showsPrices() && ! $product->price_on_request;
        $onRequest = $product->price_on_request || $priceHidden;
        $variant?->setRelation('product', $product);
        $unit = $variant ?? $product;
        $group = $this->viewer->group();
        $listOfVariants = $product->has_variants && $variant === null;
        // GP-20: no price is resolved for a group that sees none (nothing to show, nothing to leak).
        $viewerPrice = null;
        $range = null;

        if (! $onRequest) {
            $book ??= $this->prices->preload([$unit], $group);
            $viewerPrice = $this->prices->for($unit, $group, $book);

            // A group with price data: the range of its variant prices (one query for the page); otherwise the card's own retail range.
            if ($listOfVariants && $book !== null) {
                $range = ($ranges ?? $this->prices->variantRanges([$product->id], $group, $book))[$product->id] ?? null;
            }
        }

        $final = $range['min'] ?? ($viewerPrice !== null ? $viewerPrice->unit : 0);
        $old = $viewerPrice?->oldPrice;
        // CP-09: whether the shown price is a contract one; such a price has nothing struck through (CP-04).
        $contract = $range !== null ? ($range['contract'] ?? false) : $viewerPrice?->source === PriceSource::Contract;

        // BN-20: the struck price of a bundle is what its parts cost. The sum cached on the card is the retail one of all
        // parts, so a list shows it only to a viewer without own prices and, since it cannot tell which parts are closed
        // (NF-143), without closed categories.
        if ($viewerPrice !== null && $product->isBundle()) {
            $cached = $product->bundle_parts_price === null || $product->bundle_issue !== null
                || $access->restrictsCategories() || $this->prices->hasData($group) || isset($this->closedBundles()[$product->id])
                ? null : Money::fromRubles($product->bundle_parts_price);
            $old = $contract ? null : ($partsSum ?? $cached);
        }

        $discount = $viewerPrice === null || ! $access->allowsSection(StorefrontSection::Promotions) ? null : $this->discount($final, $old);
        $oldPrice = $viewerPrice !== null && $discount !== null && $old !== null ? Money::format($old) : null;
        $retailPrice = $viewerPrice !== null && $viewerPrice->retailStrike !== null ? Money::format($viewerPrice->retailStrike) : null;
        $tiers = $viewerPrice !== null && ! $listOfVariants ? $this->tierRows($viewerPrice) : [];
        $loginPrice = $priceHidden && $access->priceDisplay === PriceDisplayMode::Login;

        $productActions = $this->availability->actionsFor($unit);
        // BN-16: nobody waits for a bundle to come back in stock.
        $waitable = ! $product->isBundle();
        $image = $product->relationLoaded('mainImage') ? $product->mainImage : null;
        $url = route('product.show', $linkVariantId !== null ? ['slug' => $product->slug, 'variant' => $linkVariantId] : $product->slug, $absolute);

        return new ProductView(
            product: $product,
            url: $url,
            priceOnRequest: $onRequest,
            price: match (true) {
                $loginPrice => __('customer_groups.storefront.price_login'),
                $onRequest => __('storefront.product.price_on_request'),
                $listOfVariants => $this->fromPrice($final, $range['max'] ?? ($product->final_price_max !== null ? Money::fromRubles($product->final_price_max) : $final)),
                default => Money::format($final),
            },
            oldPrice: $oldPrice,
            discount: $discount,
            labels: $this->labels($product, $oldPrice !== null, $access),
            availability: $this->availability($unit, $access),
            mode: $productActions->mode,
            // BN-63: a bundle with a choice is bought on its page, a list only links there.
            actions: match (true) {
                $listOfVariants => $this->listActions($productActions),
                ! $onPage && $product->isBundle() && $product->bundle_has_choice => $this->listActions($productActions, $waitable),
                default => $this->actions($productActions, $waitable),
            },
            productActions: $productActions,
            image: $image !== null ? $this->image($image, $product) : null,
            placeholderUrl: $this->placeholderUrl(),
            age: $this->age->forProduct($product),
            priceHidden: $priceHidden,
            priceLoginUrl: $loginPrice ? route('customer.login', [], $absolute) : null,
            hasVariants: $product->has_variants,
            variant: $variant,
            retailPrice: $retailPrice,
            tierCaption: $tiers !== [] ? __('group_prices.tier_caption', ['qty' => $tiers[0]['min'], 'price' => $tiers[0]['price']]) : null,
            unitKopecks: $viewerPrice?->unit,
            tiers: $tiers,
            contract: $contract,
        );
    }

    /**
     * The tier rows of a price (GP-10): quantity, unit price in kopecks and as text, saving in percent against quantity 1.
     *
     * @return list<array{min: int, kopecks: int, price: string, saving: int}>
     */
    private function tierRows(ViewerPrice $price): array
    {
        $rows = [];

        foreach ($price->tiers as $tier) {
            $rows[] = ['min' => $tier['min'], 'kopecks' => $tier['price'], 'price' => Money::format($tier['price']), 'saving' => $price->saving($tier['price'])];
        }

        return $rows;
    }

    /**
     * Price text of a card with variants in a listing (VR-08): «от X ₽» when the active variants differ in price.
     */
    private function fromPrice(int $min, int $max): string
    {
        return $max > $min
            ? __('variant_storefront.price_from', ['price' => Money::format($min)])
            : Money::format($min);
    }

    /**
     * Discount in whole percent for an old price over the final price (kopecks), null when there is none.
     */
    private function discount(int $final, ?int $old): ?int
    {
        return $old === null || $old <= 0 || $final >= $old ? null : (int) round(($old - $final) * 100 / $old);
    }

    /**
     * What the product page needs to know about one variant in the picker (VR-09): price, availability and the buttons
     * that are possible for it. Costs no queries when the page's {@see PriceBook} is passed (the variant carries its card).
     *
     * `kop`, `tiers` and `retail` are the viewer group's own price data (GP-10): the unit price at quantity 1 in kopecks,
     * the tiers `[min_qty, kopecks]` and the struck-through retail price; none of them exists for a group without prices.
     *
     * @return array{price: string, old: string|null, discount: int|null, kop: int|null, tiers: list<array{int, int}>, retail: string|null, contract: bool, stock: array{text: string, state: string}|null, can: array{cart: bool, reserve: bool, inquire: bool, out: bool}, cartLabel: string, backorder: bool, reserveRow: bool, max: int|null, notify: bool, promo: bool}
     */
    public function variantState(Product $product, ProductVariant $variant, ?PriceBook $book = null): array
    {
        $access = $this->viewer->access();
        $variant->setRelation('product', $product);
        $actions = $this->availability->actionsFor($variant);
        $kind = $actions->cartKind($this->sales->reservation_via_cart);
        $onRequest = $product->price_on_request || ! $access->showsPrices();
        $viewerPrice = null;

        if (! $onRequest) {
            $group = $this->viewer->group();
            $viewerPrice = $this->prices->for($variant, $group, $book ?? $this->prices->preload([$variant], $group));
        }

        $discount = $viewerPrice === null || ! $access->allowsSection(StorefrontSection::Promotions) ? null : $this->discount($viewerPrice->unit, $viewerPrice->oldPrice);
        $loginPrice = ! $access->showsPrices() && ! $product->price_on_request && $access->priceDisplay === PriceDisplayMode::Login;

        return [
            'price' => match (true) {
                $loginPrice => __('customer_groups.storefront.price_login'),
                $viewerPrice === null => __('storefront.product.price_on_request'),
                default => Money::format($viewerPrice->unit),
            },
            'old' => $viewerPrice !== null && $discount !== null && $viewerPrice->oldPrice !== null ? Money::format($viewerPrice->oldPrice) : null,
            'discount' => $discount,
            'kop' => $viewerPrice?->unit,
            // PM-05: whether the discount engine treats the variant as on promotion, whatever the page may show.
            'promo' => $viewerPrice !== null && ($viewerPrice->source === PriceSource::Contract || ($viewerPrice->oldPrice !== null && $viewerPrice->oldPrice > $viewerPrice->unit)),
            'contract' => $viewerPrice?->source === PriceSource::Contract,
            'tiers' => $viewerPrice !== null ? array_map(fn (array $tier): array => [$tier['min'], $tier['price']], $viewerPrice->tiers) : [],
            'retail' => $viewerPrice !== null && $viewerPrice->retailStrike !== null ? Money::format($viewerPrice->retailStrike) : null,
            'stock' => $this->availability($variant, $access),
            'can' => [
                'cart' => $kind !== null,
                'reserve' => $actions->hasReservationButton() && $actions->canReserve,
                'inquire' => $actions->canInquire,
                'out' => $actions->outOfStock,
            ],
            'cartLabel' => self::cartLabel($actions, $kind),
            'backorder' => $actions->backorder,
            'reserveRow' => $kind === CartLineKind::Reservation,
            'max' => $actions->cartMaxQty($kind),
            'notify' => $this->backInStock->shows($actions),
        ];
    }

    /**
     * Gallery of a product page: every photo with all variants.
     *
     * @return list<array{thumb: string, src: string, full: string, srcset: string, width: int, height: int, alt: string, option_value_id: int|null}>
     */
    public function gallery(Product $product): array
    {
        $items = [];

        $total = count($product->images);

        foreach ($product->images as $image) {
            $number = count($items) + 1;
            $items[] = [
                'thumb' => $image->urlSmall(),
                'src' => $image->urlMedium(),
                'full' => $image->urlLarge(),
                'srcset' => $image->srcset(),
                'width' => $image->width,
                'height' => $image->height,
                'alt' => $image->alt ?: ($number === 1 ? $product->name : __('a11y.photo_of', ['name' => $product->name, 'n' => $number, 'total' => $total])),
                'option_value_id' => $image->option_value_id,
            ];
        }

        return $items;
    }

    public function placeholderUrl(): ?string
    {
        $path = $this->appearance->placeholder_image;

        return $path !== null && $path !== '' ? Storage::disk('public')->url($path) : null;
    }

    /**
     * @return list<array{key: string, text: string}>
     */
    private function labels(Product $product, bool $onSale, AccessSet $access): array
    {
        $labels = [];
        $featured = $access->allowsSection(StorefrontSection::Featured);

        if ($product->isBundle()) {
            $labels[] = ['key' => 'bundle', 'text' => __('bundles.storefront.label')];
        }

        if ($featured && $product->is_featured) {
            $labels[] = ['key' => 'hit', 'text' => __('storefront.labels.hit')];
        }

        if ($featured && $product->is_new) {
            $labels[] = ['key' => 'new', 'text' => __('storefront.labels.new')];
        }

        if ($onSale) {
            $labels[] = ['key' => 'sale', 'text' => __('storefront.labels.sale')];
        }

        return $labels;
    }

    /**
     * Availability by the stock display mode; nothing when stock is not tracked in the shop or for the product.
     *
     * @return array{text: string, state: string}|null
     */
    public function availability(Stockable $unit, AccessSet $access): ?array
    {
        // CG-27: the display mode of the group; «inherit» follows the sales settings.
        $display = $access->stockDisplay->resolve($this->sales->stock_display);

        $available = $unit->availableQty();

        if (! $this->sales->stock_tracking || $available === null) {
            return null;
        }

        if ($available <= 0) {
            return ['text' => __('storefront.availability.out'), 'state' => 'out'];
        }

        // BN-60: the number of a bundle with a choice depends on the choice.
        if ($unit instanceof Product && $unit->isBundle() && $unit->bundle_has_choice) {
            return ['text' => __('storefront.availability.in'), 'state' => 'in'];
        }

        if ($display === StockDisplay::Exact) {
            return ['text' => __('storefront.availability.exact', ['qty' => $available, 'unit' => $unit->stockProduct()->unit]), 'state' => 'in'];
        }

        // LS-04: the shop-wide threshold, the unit's own one only with the separate switch.
        if ($display === StockDisplay::Low && $available <= app(LowStockThreshold::class)->storefront($unit)) {
            return ['text' => __('storefront.availability.low'), 'state' => 'low'];
        }

        return ['text' => __('storefront.availability.in'), 'state' => 'in'];
    }

    /**
     * Buttons by the effective mode adjusted by stock (5.6). A disabled button is shown but not clickable.
     *
     * @return list<array{key: string, label: string, primary: bool, disabled: bool, single?: bool, reserve?: bool}>
     */
    private function actions(ProductActions $actions, bool $waitable = true): array
    {
        $buttons = [];

        if ($actions->outOfStock) {
            // Cart / reservation buttons are replaced by «Сообщить о поступлении» (BS-01) or are inactive with the
            // «Нет в наличии» caption (one is enough).
            $buttons[] = $this->outOfStockAction($actions, $waitable);
        } else {
            // MR-03: with «Резерв через корзину» a reservation product gets «В резерв» (adds to the cart) as its main button.
            $kind = $actions->cartKind($this->sales->reservation_via_cart);

            if ($kind !== null) {
                $buttons[] = [
                    'key' => 'cart',
                    'label' => self::cartLabel($actions, $kind),
                    'primary' => true,
                    'disabled' => false,
                ] + ($kind === CartLineKind::Reservation ? ['reserve' => true] : []);
            }

            if ($actions->hasReservationButton() && $actions->canReserve) {
                // The old one-product form stays reachable as a link; cards of listings leave it out (`single`).
                $buttons[] = $this->sales->reservation_via_cart && $kind !== null
                    ? ['key' => 'reservation', 'label' => __('storefront.actions.reservation_single'), 'primary' => false, 'disabled' => false, 'single' => true]
                    : ['key' => 'reservation', 'label' => __('storefront.actions.reservation'), 'primary' => $buttons === [], 'disabled' => false];
            }
        }

        if ($actions->canInquire) {
            $buttons[] = ['key' => 'inquiry', 'label' => __('storefront.actions.inquiry'), 'primary' => $buttons === [], 'disabled' => false];
        }

        return $buttons;
    }

    /**
     * @return array{key: string, label: string, primary: bool, disabled: bool}
     */
    private function outOfStockAction(ProductActions $actions, bool $waitable = true): array
    {
        return $waitable && $this->backInStock->shows($actions)
            ? ['key' => 'notify', 'label' => __('back_in_stock.button'), 'primary' => true, 'disabled' => false]
            : ['key' => 'unavailable', 'label' => __('sales.actions.out_of_stock'), 'primary' => true, 'disabled' => true];
    }

    /**
     * Caption of the add-to-cart button: «В резерв» for a reservation row, «Заказать (под заказ)» for a back-ordered
     * product, «В корзину» otherwise (a `flexible` product is added as «В корзину», the choice is made at checkout).
     */
    public static function cartLabel(ProductActions $actions, ?CartLineKind $kind): string
    {
        return match (true) {
            $kind === CartLineKind::Reservation => __('storefront.actions.reserve_to_cart'),
            $actions->backorder => __('sales.actions.backorder'),
            default => __('storefront.actions.cart'),
        };
    }

    /**
     * Buttons of a card with variants in a listing (VR-08): nothing is added to the cart or reserved from a list,
     * «Выбрать» opens the card instead. An out of stock card and the inquiry button behave as before.
     *
     * @return list<array{key: string, label: string, primary: bool, disabled: bool}>
     */
    private function listActions(ProductActions $actions, bool $waitable = true): array
    {
        $buttons = [];

        if ($actions->outOfStock) {
            $buttons[] = $this->outOfStockAction($actions, $waitable);
        } elseif ($actions->cartKind($this->sales->reservation_via_cart) !== null || ($actions->hasReservationButton() && $actions->canReserve)) {
            $buttons[] = ['key' => 'select', 'label' => __('variant_storefront.choose'), 'primary' => true, 'disabled' => false];
        }

        if ($actions->canInquire) {
            $buttons[] = ['key' => 'inquiry', 'label' => __('storefront.actions.inquiry'), 'primary' => $buttons === [], 'disabled' => false];
        }

        return $buttons;
    }

    /**
     * @return array{src: string, srcset: string, width: int, height: int, alt: string}
     */
    private function image(ProductImage $image, Product $product): array
    {
        return [
            'src' => $image->urlMedium(),
            'srcset' => $image->srcset(),
            'width' => $image->width,
            'height' => $image->height,
            'alt' => $image->alt ?: $product->name,
        ];
    }

    /**
     * NF-143: a component of a category that is switched off has no price to be seen, so a list must not strike the sum
     * that holds it; the card finds it per part. No query while no category is switched off.
     *
     * @return array<int, true> by bundle id
     */
    private function closedBundles(): array
    {
        if ($this->closedBundles === null) {
            $hidden = $this->tree->hiddenCategoryIds();
            $this->closedBundles = $hidden === [] ? [] : DB::table('bundle_items')
                ->join('products', 'products.id', '=', 'bundle_items.product_id')
                ->whereIn('products.category_id', $hidden)
                ->distinct()
                ->pluck('bundle_items.bundle_id')
                ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
                ->all();
        }

        return $this->closedBundles;
    }
}
