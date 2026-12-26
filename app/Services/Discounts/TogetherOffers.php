<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\BundleChoiceBase;
use App\Enums\BundleChoiceMode;
use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundlePart;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
     * what the visitor's cart already holds of the pair and, where the discount needs them, the parts of the bundle
     * companions (both read by the companion query). No query without a matching rule; with one at most three: the
     * cards, their photos, the variants.
     *
     * @return array{products: list<Product>, rules: array<int, DiscountRuleData>, variants: array<int, list<ProductVariant>>, parts: array<int, list<BundlePart>>, mainRows: array<int, int>, cartQty: array<int, int>} `mainRows`: variant key of the main product in the cart => quantity
     */
    public function companions(Product $main, Request $request): array
    {
        $rules = $this->offered($main);
        $found = ['products' => [], 'rules' => $rules, 'variants' => [], 'parts' => [], 'mainRows' => [], 'cartQty' => []];

        if ($rules === []) {
            return $found;
        }

        $query = $this->companionQuery(array_keys($rules))->with('mainImage');
        $mine = $this->carts->visitorItems($request);

        if ($mine !== null) {
            $query->addSelect([
                // One value per variant of the main product in the cart: key × 1000 + quantity (at most 999).
                'main_in_cart' => $mine->selectRaw('group_concat(cart_items.variant_key * '.self::ROW.' + cart_items.qty)')->where('cart_items.product_id', $main->id),
                'own_in_cart' => $this->carts->visitorItems($request)?->selectRaw('sum(cart_items.qty)')->whereColumn('cart_items.product_id', 'products.id'),
            ]);
        }

        [$loaded, $found['parts']] = $this->read($query);

        foreach (array_keys($rules) as $id) {
            $product = $loaded->get($id);

            if ($product !== null) {
                $found['products'][] = $product;
                $found['cartQty'][$id] = (int) $product->getAttribute('own_in_cart');
            }
        }

        foreach (array_filter(explode(',', (string) $loaded->first()?->getAttribute('main_in_cart'))) as $row) {
            // Two lines of one bundle with different choices share the variant key 0.
            $found['mainRows'][intdiv((int) $row, self::ROW)] = ($found['mainRows'][intdiv((int) $row, self::ROW)] ?? 0) + (int) $row % self::ROW;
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
     * @param  array{products: list<Product>, rules: array<int, DiscountRuleData>, variants: array<int, list<ProductVariant>>, parts: array<int, list<BundlePart>>, mainRows: array<int, int>, cartQty: array<int, int>}  $companions
     * @param  list<BundlePart>  $mainParts  the parts of the main product when it is a bundle, already read by its page
     * @return array{offers: list<array<string, mixed>>, variantIds: list<int>}|null `variantIds`: the variants with any offer
     */
    public function block(Product $main, ProductView $view, array $companions, ?PriceBook $book, ?VariantPickerData $picker = null, array $mainParts = []): ?array
    {
        if ($companions['products'] === [] || $view->priceOnRequest) {
            return null;
        }

        // BN-72: until the choice is known a bundle counts with its base variants.
        $mainParts = BundleChoice::base($mainParts, $this->bundles->choicePriceBase()) ?? [];

        // Variant id (0: the product itself) => the row of one main unit.
        $mains = [];

        if ($picker !== null) {
            foreach ($picker->lines as $id => $line) {
                if ($line['cart']) {
                    $mains[$id] = new DiscountLine('m', (int) $main->id, $id, $main->category_id, $main->brand, 1, $line['price'], $line['promo'], false, $line['cost']);
                }
            }
        } elseif ($view->unitKopecks !== null && $view->productActions->hasCartButton()) {
            $mains[0] = $this->line('m', $main, $view->variant, $view->unitKopecks, $book, $mainParts);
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

            $units = $this->companionLines($product, $companions['variants'], $book, $companions['parts'][$product->id] ?? []);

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
                        'benefit' => __('discounts.together.'.($product->has_variants ? 'benefit_from' : 'benefit'), ['sum' => Money::format($discount)]),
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
                    // Which choice of a main bundle is in the cart is not known here: the neutral caption.
                    $more = ! $main->bundle_has_choice && $this->givesMore($mains, $companions, (int) $product->id, $lines[$variantId], $rules, $contexts);
                    $button = $more ? 'add_one' : 'add_plain';
                }

                $perVariant[$variantId]['button'] = __('discounts.together.'.$button);
            }

            // BN-72: a bundle with a choice has one price but is bought on its page.
            $choose = $product->bundle_has_choice ? ['choice' => true] : [];
            $card = $this->presenter->present($product, false, null, null, $book, []);
            $offers[] = $choose + [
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

        $mainParts = $this->bundleAvailability->forView($main)->parts ?? [];
        // The group prices of everything the block looks at, in one load.
        $book = $this->presenter->priceBook([$variant ?? $main, ...$companions['products'], ...array_merge([], ...array_values($companions['variants'])), ...$this->units($companions['parts']), ...$this->units([$mainParts])]);
        $view = $this->presenter->present($main, false, $variant, null, $book);
        $block = $this->block($main, $view, $companions, $book, mainParts: $mainParts);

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
     * @param  list<BundlePart>  $parts  of a bundle companion, empty when the discount does not need them
     * @return list<DiscountLine>
     */
    private function companionLines(Product $product, array $variants, ?PriceBook $book, array $parts): array
    {
        if ($product->price_on_request) {
            return [];
        }

        // BN-56: a bundle with a choice is offered only while the choice works, whatever its cache says.
        if ($product->bundle_has_choice && ! $this->bundles->choiceAllowed()) {
            return [];
        }

        $units = $product->has_variants ? ($variants[$product->id] ?? []) : [null];
        $lines = [];

        foreach ($units as $variant) {
            if ($this->availability->actionsFor($variant ?? $product)->cartKind($this->sales->reservation_via_cart) === null) {
                continue;
            }

            $price = $this->prices->for($variant ?? $product, $this->viewer->group(), $book)->unit;
            $lines[] = $this->line('c', $product, $variant, $price, $book, $parts);
        }

        usort($lines, fn (DiscountLine $a, DiscountLine $b): int => [$a->unitPrice, $a->variantId] <=> [$b->unitPrice, $b->variantId]);

        return $lines;
    }

    /**
     * The visible companion cards. A bundle row in the cart also carries what its parts cost (BN-22) and, for a group
     * with its own prices, their sum at those prices (BN-21): while either matters, the parts are read by the same query,
     * one row per part.
     *
     * @param  list<int>  $ids
     * @return Builder<Product>
     */
    private function companionQuery(array $ids): Builder
    {
        $query = Product::query()->storefront()->whereKey($ids);

        if ($this->auto->floor() !== DiscountFloor::Cost && ! ($this->bundles->countsAsDiscounted() && $this->prices->hasData($this->viewer->group()))) {
            return $query;
        }

        $parts = DB::table('bundle_items as bi')
            ->join('products as cp', 'cp.id', '=', 'bi.product_id')
            ->leftJoin('product_variants as cv', 'cv.id', '=', 'bi.variant_id')
            ->whereIn('bi.bundle_id', $ids)
            ->select([
                'bi.bundle_id as part_bundle', 'bi.qty as part_qty', 'bi.product_id as part_product', 'bi.variant_id as part_variant', 'bi.choice as part_choice',
                'cp.final_price as part_final', 'cp.display_old_price as part_old', 'cp.cost_price as part_cost',
                'cv.final_price as part_variant_final', 'cv.display_old_price as part_variant_old', 'cv.cost_price as part_variant_cost',
            ]);

        return $query->leftJoinSub($parts, 'part', 'part.part_bundle', '=', 'products.id')->select(['products.*', 'part.*']);
    }

    /**
     * The cards of {@see companionQuery()} by id, and the parts of the bundles among them as the units the cart prices.
     *
     * @param  Builder<Product>  $query
     * @return array{Collection<int, Product>, array<int, list<BundlePart>>}
     */
    private function read(Builder $query): array
    {
        $rows = $query->get();
        $parts = [];
        $open = [];

        foreach ($rows as $row) {
            $productId = $row->getAttribute('part_product');

            if ($productId === null) {
                continue;
            }

            // BN-72, NF-161: a choosable row is priced through its base variant, never as the card.
            if ($row->getAttribute('part_choice') !== BundleChoiceMode::None->value) {
                $open[$row->id][(int) $productId] = (int) $row->getAttribute('part_qty');

                continue;
            }

            $variantId = $row->getAttribute('part_variant') === null ? null : (int) $row->getAttribute('part_variant');
            $product = (new Product)->newFromBuilder([
                'id' => (int) $productId, 'final_price' => $row->getAttribute('part_final'),
                'display_old_price' => $row->getAttribute('part_old'), 'cost_price' => $row->getAttribute('part_cost'),
            ]);
            $variant = $variantId === null ? null : (new ProductVariant)->newFromBuilder([
                'id' => $variantId, 'product_id' => (int) $productId, 'final_price' => $row->getAttribute('part_variant_final'),
                'display_old_price' => $row->getAttribute('part_variant_old'), 'cost_price' => $row->getAttribute('part_variant_cost'),
            ]);
            $parts[$row->id][] = new BundlePart((int) $productId, $variantId, (int) $row->getAttribute('part_qty'), 0, $product, $variant);
        }

        if ($open !== [] && $this->bundles->choiceAllowed()) {
            foreach ($this->baseParts($open) as $bundleId => $base) {
                $parts[$bundleId] = [...($parts[$bundleId] ?? []), ...$base];
            }
        }

        // Without a base variant for every choosable row nothing is known of the composition.
        foreach ($open as $bundleId => $cards) {
            if (count(array_filter($parts[$bundleId] ?? [], fn (BundlePart $part): bool => isset($cards[$part->productId]))) < count($cards)) {
                unset($parts[$bundleId]);
            }
        }

        return [$rows->keyBy('id'), $parts];
    }

    /**
     * BN-61: the base variant of every choosable row of these bundles, one query for all of them.
     *
     * @param  array<int, array<int, int>>  $open  quantity by card id, by bundle id
     * @return array<int, list<BundlePart>> resolved parts by bundle id
     */
    private function baseParts(array $open): array
    {
        $variants = DB::table('bundle_items as bi')
            ->join('product_variants as v', 'v.product_id', '=', 'bi.product_id')
            ->whereIn('bi.bundle_id', array_keys($open))
            ->where('bi.choice', '!=', BundleChoiceMode::None->value)
            ->where('v.is_active', true)
            ->whereNull('v.deleted_at')
            ->where(fn ($query) => $query->where('bi.choice', BundleChoiceMode::Any->value)
                ->orWhereExists(fn ($sub) => $sub->from('bundle_item_variants as e')->whereColumn('e.bundle_item_id', 'bi.id')->whereColumn('e.variant_id', 'v.id')))
            ->orderBy('v.sort_order')
            ->orderBy('v.id')
            ->get(['bi.bundle_id', 'v.id', 'v.product_id', 'v.final_price', 'v.display_old_price', 'v.cost_price']);
        $dearest = $this->bundles->choicePriceBase() === BundleChoiceBase::Max;
        $picked = [];

        foreach ($variants as $variant) {
            $current = $picked[$variant->bundle_id][$variant->product_id] ?? null;
            $price = Money::fromRubles((string) $variant->final_price);

            if ($current === null || ($dearest ? $price > Money::fromRubles((string) $current->final_price) : $price < Money::fromRubles((string) $current->final_price))) {
                $picked[$variant->bundle_id][$variant->product_id] = $variant;
            }
        }

        $parts = [];

        foreach ($picked as $bundleId => $cards) {
            foreach ($cards as $productId => $row) {
                $card = (new Product)->newFromBuilder(['id' => (int) $productId]);
                $variant = (new ProductVariant)->newFromBuilder([
                    'id' => (int) $row->id, 'product_id' => (int) $productId, 'final_price' => $row->final_price,
                    'display_old_price' => $row->display_old_price, 'cost_price' => $row->cost_price,
                ]);
                $parts[$bundleId][] = new BundlePart((int) $productId, (int) $row->id, $open[$bundleId][$productId], 0, $card, $variant);
            }
        }

        return $parts;
    }

    /**
     * The price units of bundle parts, to load their group prices together with everything else of the page.
     *
     * @param  array<int, list<BundlePart>>  $parts
     * @return list<Product|ProductVariant>
     */
    public function units(array $parts): array
    {
        $units = [];

        foreach (array_merge([], ...array_values($parts)) as $part) {
            foreach ($part->isOpen() ? $part->options : [$part] as $resolved) {
                $units[] = $resolved->unit();
            }
        }

        return array_values(array_filter($units));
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
        [$products, $parts] = $this->read($this->companionQuery($ids));
        $variants = $this->variantsOf(array_values($products->all()));
        $book = $this->prices->preload([...$products->values()->all(), ...array_merge([], ...array_values($variants)), ...$this->units($parts)], $this->viewer->group());
        $hints = [];

        foreach ($wanted as $rule) {
            if (count($hints) === self::CART_HINTS) {
                break;
            }

            foreach ($rule->companionIds as $id) {
                $product = $products->get($id);

                if ($product === null || ! $this->wouldGive($rule, $lines, $this->companionLines($product, $variants, $book, $parts[$product->id] ?? []), $rules, $context)) {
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
     * One unit as a row of the engine, with the price, purchase price and promotion flag of the same row in a cart.
     *
     * @param  list<BundlePart>  $parts  of a bundle, empty when the discount does not need them
     */
    private function line(string $key, Product $product, ?ProductVariant $variant, int $price, ?PriceBook $book, array $parts): DiscountLine
    {
        $group = $this->viewer->group();

        if ($variant === null && $product->isBundle()) {
            $cost = $this->bundlePricer->cost($parts);
            $discounted = false;

            if ($this->bundles->countsAsDiscounted()) {
                // A group without own prices pays the retail sum the card holds.
                $sum = $parts !== [] && $this->prices->hasData($group)
                    ? $this->bundlePricer->viewerSum($parts, $this->prices, $group, $book)[0]
                    : Money::fromRubles((string) ($product->bundle_parts_price ?? '0'));
                $discounted = $sum > $price;
            }
        } else {
            $own = $variant->cost_price ?? $product->cost_price;
            $cost = $own === null ? null : Money::fromRubles((string) $own);
            $old = $this->prices->for($variant ?? $product, $group, $book)->oldPrice;
            $discounted = $old !== null && $old > $price;
        }

        return new DiscountLine($key, (int) $product->id, $variant?->id, $product->category_id, $product->brand, 1, $price,
            $discounted, false, $cost);
    }
}
