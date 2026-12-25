<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleLoader;
use App\Services\Bundles\BundlePricer;
use App\Services\Cart\CartService;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\ProductView;
use App\Services\Orders\OrderChannelResolver;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\ViewerPrices;
use App\Services\Sales\AvailabilityService;
use App\Services\Variants\VariantPickerData;
use App\Settings\SalesSettings;
use App\Support\Money;
use App\Support\QtyLimit;
use Illuminate\Http\Request;

/**
 * BT-04…BT-06: what «Купите вместе» offers to the buyer: the block of a main product, the check behind «Добавить оба» and
 * the hint of the cart. Every price and discount is calculated here; the rules come from the cache of DS-13, so a product
 * without a matching rule costs no query.
 */
final class TogetherOffers
{
    /** The base of the «variant key, quantity» values of the cart rows. */
    private const ROW = QtyLimit::MAX + 1;

    /** BT-06: the most «add the companion» hints of a cart. */
    public const CART_HINTS = 2;

    public function __construct(
        private readonly TogetherFeature $feature,
        private readonly AutoDiscounts $auto,
        private readonly DiscountEngine $engine,
        private readonly ViewerContext $viewer,
        private readonly OrderChannelResolver $channels,
        private readonly ViewerPrices $prices,
        private readonly ProductPresenter $presenter,
        private readonly AvailabilityService $availability,
        private readonly BundleFeatures $bundles,
        private readonly BundleAvailability $bundleAvailability,
        private readonly BundleLoader $bundleLoader,
        private readonly BundlePricer $bundlePricer,
        private readonly SalesSettings $sales,
        private readonly CartService $carts,
    ) {}

    /**
     * The rules this viewer is shown for a main product, in the order of the rules (BT-04).
     *
     * @return list<DiscountRuleData>
     */
    public function rulesFor(Product $main): array
    {
        return array_values(array_filter($this->shownRules(), fn (DiscountRuleData $rule): bool => $rule->inScope((int) $main->id, $main->category_id, $main->brand)));
    }

    /**
     * Companion id => the first rule that offers it, in the order of the rules, then of the list.
     *
     * @return array<int, DiscountRuleData>
     */
    public function offered(Product $main): array
    {
        $offered = [];

        foreach ($this->rulesFor($main) as $rule) {
            foreach ($rule->companionIds as $id) {
                if ($id !== (int) $main->id) {
                    $offered[$id] ??= $rule;
                }
            }
        }

        return $offered;
    }

    /**
     * The visible companion cards of a main product with their first photo, the variants of the companions that have them,
     * and what the visitor's cart already holds of the pair (asked in the companion query). No query without a matching
     * rule; with one at most three: the cards, their photos, the variants.
     *
     * @return array{products: list<Product>, rules: array<int, DiscountRuleData>, variants: array<int, list<ProductVariant>>, mainRows: array<int, int>, cartQty: array<int, int>} `mainRows`: variant key of the main product in the cart => quantity
     */
    public function companions(Product $main, Request $request): array
    {
        $rules = $this->offered($main);
        $found = ['products' => [], 'rules' => $rules, 'variants' => [], 'mainRows' => [], 'cartQty' => []];

        if ($rules === []) {
            return $found;
        }

        $query = Product::query()->storefront()->whereKey(array_keys($rules))->with('mainImage');
        $mine = $this->carts->visitorItems($request);

        if ($mine !== null) {
            $query->addSelect([
                // One value per variant of the main product in the cart: key × 1000 + quantity (at most 999).
                'main_in_cart' => $mine->selectRaw('group_concat(cart_items.variant_key * '.self::ROW.' + cart_items.qty)')->where('cart_items.product_id', $main->id),
                'own_in_cart' => $this->carts->visitorItems($request)?->selectRaw('sum(cart_items.qty)')->whereColumn('cart_items.product_id', 'products.id'),
            ]);
        }

        $loaded = $query->get()->keyBy('id');

        foreach (array_keys($rules) as $id) {
            $product = $loaded->get($id);

            if ($product !== null) {
                $found['products'][] = $product;
                $found['cartQty'][$id] = (int) $product->getAttribute('own_in_cart');
            }
        }

        foreach (array_filter(explode(',', (string) $loaded->first()?->getAttribute('main_in_cart'))) as $row) {
            $found['mainRows'][intdiv((int) $row, self::ROW)] = (int) $row % self::ROW;
        }

        $found['variants'] = $this->variantsOf($found['products']);

        return $found;
    }

    /**
     * BT-04: the offers of the block. A companion that cannot be bought, or whose pair would get no discount from the
     * «together» rule among all the rules of the viewer (priority, occupancy, stacking), is left out; the benefit shown is
     * the one the engine of the cart gives to exactly one pair, from rows built with the cart's price, purchase price and
     * promotion flag. With a variant picker every variant of the main product is calculated on its own; of a companion
     * with variants the cheapest one that gets the discount is shown («от»).
     *
     * @param  array{products: list<Product>, rules: array<int, DiscountRuleData>, variants: array<int, list<ProductVariant>>, mainRows: array<int, int>, cartQty: array<int, int>}  $companions
     * @return array{offers: list<array<string, mixed>>, variantIds: list<int>}|null `variantIds`: the variants with any offer
     */
    public function block(Product $main, ProductView $view, array $companions, ?PriceBook $book, ?VariantPickerData $picker = null): ?array
    {
        if ($companions['products'] === [] || $view->priceOnRequest) {
            return null;
        }

        $facts = $this->bundleFacts([$main, ...$companions['products']], $book);
        // Variant id (0: the product itself) => the row of one main unit.
        $mains = [];

        if ($picker !== null) {
            foreach ($picker->lines as $id => $line) {
                if ($line['cart']) {
                    $mains[$id] = new DiscountLine('m', (int) $main->id, $id, $main->category_id, $main->brand, 1, $line['price'], $line['promo'], false, $line['cost']);
                }
            }
        } elseif ($view->unitKopecks !== null && $view->productActions->hasCartButton()) {
            $mains[0] = $this->line('m', $main, $view->variant, $view->unitKopecks, $book, $facts);
        }

        if ($mains === []) {
            return null;
        }

        $rules = $this->auto->rules();
        $contexts = $this->cardContexts($rules);
        $selected = $picker !== null ? $picker->selectedId : 0;
        $limit = $this->feature->cardLimit();
        $shown = array_fill_keys(array_keys($mains), 0);
        $from = __('discounts.together.from').' ';
        $offers = [];

        foreach ($companions['products'] as $product) {
            if (min($shown) >= $limit) {
                break;
            }

            $units = $this->companionLines($product, $companions['variants'], $book, $facts);

            if ($units === []) {
                continue;
            }

            $prefix = $product->has_variants ? $from : '';
            $perVariant = [];
            $lines = [];

            foreach ($mains as $variantId => $mainLine) {
                if ($shown[$variantId] >= $limit) {
                    continue;
                }

                // The cheapest unit of the companion that gets the discount with this main unit.
                foreach ($units as $line) {
                    $discount = $this->togetherDiscount([$mainLine, $line], $rules, $contexts, 'c');

                    if ($discount <= 0) {
                        continue;
                    }

                    $shown[$variantId]++;
                    $lines[$variantId] = $line;
                    $perVariant[$variantId] = [
                        'price' => $prefix.Money::format($line->unitPrice),
                        'discounted' => $prefix.Money::format($line->unitPrice - $discount),
                        'together' => Money::format($mainLine->unitPrice + $line->unitPrice - $discount),
                        'benefit' => __('discounts.together.benefit', ['sum' => Money::format($discount)]),
                    ];

                    break;
                }
            }

            if ($perVariant === []) {
                continue;
            }

            // BT-05: per variant of the main product: it is in the cart or not.
            foreach ($perVariant as $variantId => $texts) {
                $button = 'add_both';

                if (($companions['mainRows'][$variantId] ?? 0) > 0) {
                    $button = $this->givesMore($mains, $companions, (int) $product->id, $lines[$variantId], $rules, $contexts) ? 'add_one' : 'add_plain';
                }

                $perVariant[$variantId]['button'] = __('discounts.together.'.$button);
            }

            $card = $this->presenter->present($product, false, null, null, $book, []);
            $offers[] = [
                'id' => (int) $product->id,
                'name' => $product->name,
                'url' => $card->url,
                'image' => $card->image,
                'placeholder' => $card->placeholderUrl,
                'age' => $card->age,
                'from' => (bool) $product->has_variants,
                'first' => $perVariant[$selected] ?? $perVariant[array_key_first($perVariant)],
                'variants' => $picker !== null ? $perVariant : [],
            ];
        }

        if ($offers === []) {
            return null;
        }

        $variantIds = [];

        foreach ($offers as $offer) {
            $variantIds = [...$variantIds, ...array_keys($offer['variants'])];
        }

        return ['offers' => $offers, 'variantIds' => array_values(array_unique($variantIds))];
    }

    /**
     * BT-05: whether the card of the main product offers this companion to this request, by the very calculation of the
     * block.
     */
    public function cardOffers(Product $main, ?ProductVariant $variant, Product $companion, Request $request): bool
    {
        $companions = $this->companions($main, $request);

        if ($companions['products'] === []) {
            return false;
        }

        $this->bundleAvailability->forView($main);
        // The group prices of everything the block looks at, in one load.
        $book = $this->presenter->priceBook([$variant ?? $main, ...$companions['products'], ...array_merge([], ...array_values($companions['variants']))]);
        $view = $this->presenter->present($main, false, $variant, null, $book);
        $block = $this->block($main, $view, $companions, $book);

        return $block !== null && in_array((int) $companion->id, array_column($block['offers'], 'id'), true);
    }

    /**
     * What the «together» rules give when the engine calculates these rows with every rule of the viewer: the smallest
     * of the channels the page may turn out to be in.
     *
     * @param  list<DiscountLine>  $lines
     * @param  list<DiscountRuleData>  $rules
     * @param  non-empty-list<DiscountContext>  $contexts
     */
    private function togetherDiscount(array $lines, array $rules, array $contexts, ?string $key = null): int
    {
        $sums = [];

        foreach ($contexts as $context) {
            $sum = 0;

            foreach ($this->engine->evaluate($lines, $rules, $context)->rules as $applied) {
                if ($applied->rule->type === DiscountRuleType::Together) {
                    $sum += $key === null ? $applied->amount : ($applied->lines[$key] ?? 0);
                }
            }

            $sums[] = $sum;
        }

        return min($sums);
    }

    /**
     * BT-05: whether one more of this companion would add to the discount of the main rows that are in the cart and of
     * what it holds of the companion.
     *
     * @param  array<int, DiscountLine>  $mains  one main unit by variant id (0: the product itself)
     * @param  array{mainRows: array<int, int>, cartQty: array<int, int>}  $companions
     * @param  list<DiscountRuleData>  $rules
     * @param  non-empty-list<DiscountContext>  $contexts
     */
    private function givesMore(array $mains, array $companions, int $companionId, DiscountLine $one, array $rules, array $contexts): bool
    {
        $inCart = [];

        foreach ($companions['mainRows'] as $variantId => $qty) {
            if (isset($mains[$variantId])) {
                $inCart[] = $this->withQty($mains[$variantId], $qty, 'm'.$variantId);
            }
        }

        $own = $companions['cartQty'][$companionId] ?? 0;
        $rows = fn (int $qty): array => $qty > 0 ? [...$inCart, $this->withQty($one, $qty, 'c')] : $inCart;

        return $this->togetherDiscount($rows($own + 1), $rules, $contexts) > $this->togetherDiscount($rows($own), $rules, $contexts);
    }

    private function withQty(DiscountLine $line, int $qty, string $key): DiscountLine
    {
        return new DiscountLine($key, $line->productId, $line->variantId, $line->categoryId, $line->brand, $qty, $line->unitPrice, $line->discounted, $line->manual, $line->costPrice);
    }

    /**
     * The active variants of the companions that have them, one query and only when there is such a companion.
     *
     * @param  list<Product>  $products
     * @return array<int, list<ProductVariant>> by product id
     */
    private function variantsOf(array $products): array
    {
        $cards = [];

        foreach ($products as $product) {
            if ($product->has_variants) {
                $cards[$product->id] = $product;
            }
        }

        if ($cards === []) {
            return [];
        }

        $variants = [];

        foreach (ProductVariant::query()->whereIn('product_id', array_keys($cards))->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get() as $variant) {
            $variant->setRelation('product', $cards[$variant->product_id]);
            $variants[$variant->product_id][] = $variant;
        }

        return $variants;
    }

    /**
     * The rows one unit of a companion may make in a cart, cheapest first: the product, or each of its variants that can
     * be bought. Empty when it cannot be.
     *
     * @param  array<int, list<ProductVariant>>  $variants
     * @param  array<int, array{cost: int|null, sum: int|null}>  $facts
     * @return list<DiscountLine>
     */
    private function companionLines(Product $product, array $variants, ?PriceBook $book, array $facts): array
    {
        if ($product->price_on_request) {
            return [];
        }

        $units = $product->has_variants ? ($variants[$product->id] ?? []) : [null];
        $lines = [];

        foreach ($units as $variant) {
            if ($this->availability->actionsFor($variant ?? $product)->cartKind($this->sales->reservation_via_cart) === null) {
                continue;
            }

            $price = $this->prices->for($variant ?? $product, $this->viewer->group(), $book)->unit;
            $lines[] = $this->line('c', $product, $variant, $price, $book, $facts);
        }

        usort($lines, fn (DiscountLine $a, DiscountLine $b): int => [$a->unitPrice, $a->variantId] <=> [$b->unitPrice, $b->variantId]);

        return $lines;
    }

    /**
     * BN-21, BN-22: what the cart knows of a bundle row and a card does not carry: the purchase price of its parts (read,
     * in one query, only while the discounts may not go below cost) and the viewer's sum of them (read only for a group
     * with its own prices; otherwise the retail sum on the card is that sum).
     *
     * @param  list<Product>  $products
     * @return array<int, array{cost: int|null, sum: int|null}> by bundle id
     */
    private function bundleFacts(array $products, ?PriceBook $book): array
    {
        $facts = [];

        foreach ($products as $product) {
            if ($product->isBundle()) {
                $facts[$product->id] = ['cost' => null, 'sum' => $product->bundle_parts_price === null ? null : Money::fromRubles($product->bundle_parts_price)];
            }
        }

        if ($facts === []) {
            return [];
        }

        if ($this->auto->floor() === DiscountFloor::Cost) {
            foreach ($this->bundlePricer->costs(array_keys($facts)) as $id => $cost) {
                $facts[$id]['cost'] = $cost;
            }
        }

        $group = $this->viewer->group();

        if ($this->bundles->countsAsDiscounted() && $this->prices->hasData($group)) {
            foreach ($this->bundleLoader->parts(array_keys($facts)) as $id => $parts) {
                [$facts[$id]['sum']] = $this->bundlePricer->viewerSum($parts, $this->prices, $group, null);
            }
        }

        return $facts;
    }

    /**
     * BT-06: «Добавьте „Чехол“ — скидка 20%» for a cart with a main product and none of the companions of its rule; at
     * most one per rule and {@see CART_HINTS} per cart. A hint is given only when the engine would really give the
     * discount with that companion added.
     *
     * @param  list<DiscountLine>  $lines  the rows of the cart
     * @param  list<DiscountRuleData>  $rules  all rules of the cart, for their interplay
     * @return list<array{text: string, url: string}>
     */
    public function cartHints(array $lines, array $rules, DiscountContext $context): array
    {
        $inCart = array_map(fn (DiscountLine $line): int => $line->productId, $lines);
        $wanted = [];

        // The channel of this cart («pwa» is told by the page), not the one a plain request shows.
        foreach ($this->shownRules($context->channel) as $rule) {
            if (array_intersect($rule->companionIds, $inCart) !== []) {
                continue;
            }

            foreach ($lines as $line) {
                if (! $line->manual && $rule->inScope($line->productId, $line->categoryId, $line->brand)) {
                    $wanted[] = $rule;

                    break;
                }
            }
        }

        if ($wanted === []) {
            return [];
        }

        $ids = array_values(array_unique(array_merge(...array_map(fn (DiscountRuleData $rule): array => $rule->companionIds, $wanted))));
        $products = Product::query()->storefront()->whereKey($ids)->get()->keyBy('id');
        $variants = $this->variantsOf(array_values($products->all()));
        $book = $this->prices->preload([...$products->values()->all(), ...array_merge([], ...array_values($variants))], $this->viewer->group());
        $facts = $this->bundleFacts(array_values($products->all()), $book);
        $hints = [];

        foreach ($wanted as $rule) {
            if (count($hints) === self::CART_HINTS) {
                break;
            }

            foreach ($rule->companionIds as $id) {
                $product = $products->get($id);

                if ($product === null || ! $this->wouldGive($rule, $lines, $this->companionLines($product, $variants, $book, $facts), $rules, $context)) {
                    continue;
                }

                $hints[] = [
                    'text' => __('discounts.together.hint', ['name' => $product->name, 'percent' => DiscountTexts::percent($rule->value)]),
                    'url' => route('product.show', $product->slug),
                ];

                break;
            }
        }

        return $hints;
    }

    /**
     * Whether the rule gives a discount once one of these companion rows is added to the cart.
     *
     * @param  list<DiscountLine>  $lines
     * @param  list<DiscountLine>  $extras
     * @param  list<DiscountRuleData>  $rules
     */
    private function wouldGive(DiscountRuleData $rule, array $lines, array $extras, array $rules, DiscountContext $context): bool
    {
        foreach ($extras as $extra) {
            $result = $this->engine->evaluate([...$lines, $extra], $rules, $context);

            if ($result->lineFor('c') > 0 && array_filter($result->rules, fn (AppliedRule $applied): bool => $applied->rule->id === $rule->id) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The «together» rules this viewer is shown now. A plain request cannot tell the site from the installed app
     * (DS-15), so without a known channel a rule that differs between the two is left out.
     *
     * @return list<DiscountRuleData>
     */
    private function shownRules(?OrderChannel $channel = null): array
    {
        if (! $this->feature->enabled() || ! $this->viewer->access()->showsPrices()) {
            return [];
        }

        $rules = array_filter($this->auto->rules(), fn (DiscountRuleData $rule): bool => $rule->type === DiscountRuleType::Together);

        if ($rules === []) {
            return [];
        }

        $groupId = (int) $this->viewer->group()->id;

        if ($channel === null) {
            $channel = $this->channels->resolve(null);

            if ($channel === OrderChannel::Web) {
                $rules = array_filter($rules, fn (DiscountRuleData $rule): bool => ! $this->differsByApp($rule));
            }
        }

        $now = now()->getTimestamp();

        return array_values(array_filter($rules, fn (DiscountRuleData $rule): bool => $rule->showHint && $rule->hasTargets()
            && $rule->isLiveAt($now) && $rule->hasChannel($channel) && in_array($groupId, $rule->groupIds, true)));
    }

    private function differsByApp(DiscountRuleData $rule): bool
    {
        return $rule->hasChannel(OrderChannel::Web) !== $rule->hasChannel(OrderChannel::Pwa);
    }

    /**
     * The contexts a card is calculated in: its channel, and the installed app too when some rule tells the two apart.
     *
     * @param  list<DiscountRuleData>  $rules
     * @return non-empty-list<DiscountContext>
     */
    private function cardContexts(array $rules): array
    {
        $groupId = (int) $this->viewer->group()->id;
        $channel = $this->channels->resolve(null);
        $contexts = [$this->auto->context($groupId, $channel)];

        if ($channel === OrderChannel::Web && array_filter($rules, fn (DiscountRuleData $rule): bool => $this->differsByApp($rule)) !== []) {
            $contexts[] = $this->auto->context($groupId, OrderChannel::Pwa);
        }

        return $contexts;
    }

    /**
     * PM-05, BN-21: whether the engine treats the unit as one on promotion.
     *
     * @param  array<int, array{cost: int|null, sum: int|null}>  $facts
     */
    private function isDiscounted(Product $product, ?ProductVariant $variant, int $price, ?PriceBook $book, array $facts): bool
    {
        if ($variant === null && $product->isBundle()) {
            return $this->bundles->countsAsDiscounted() && ($facts[$product->id]['sum'] ?? 0) > $price;
        }

        $old = $this->prices->for($variant ?? $product, $this->viewer->group(), $book)->oldPrice;

        return $old !== null && $old > $price;
    }

    /**
     * One unit as a row of the engine, with the price, purchase price and promotion flag of the same row in a cart.
     *
     * @param  array<int, array{cost: int|null, sum: int|null}>  $facts
     */
    private function line(string $key, Product $product, ?ProductVariant $variant, int $price, ?PriceBook $book, array $facts): DiscountLine
    {
        if ($variant === null && $product->isBundle()) {
            $cost = $facts[$product->id]['cost'] ?? null;
        } else {
            $own = $variant->cost_price ?? $product->cost_price;
            $cost = $own === null ? null : Money::fromRubles((string) $own);
        }

        return new DiscountLine($key, (int) $product->id, $variant?->id, $product->category_id, $product->brand, 1, $price,
            $this->isDiscounted($product, $variant, $price, $book, $facts), false, $cost);
    }
}
