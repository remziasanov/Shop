<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\BundleChoiceMode;
use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Enums\PriceSource;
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
        private readonly BundleChoice $choice,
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
     * with variants the cheapest one that gets the discount is shown («от»). The variant of a choosable row of a bundle,
     * in either role, is not known on a card: the offer shows the benefit of its worst choice (BN-72), with «от» when
     * other choices give more, and is left out when some choice gives nothing.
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

        // Variant id (0: the product itself) => every way the row of one main unit may look (one unless it is a choice).
        $mains = [];

        if ($picker !== null) {
            foreach ($picker->lines as $id => $line) {
                if ($line['cart']) {
                    $mains[$id] = [new DiscountLine('m', (int) $main->id, $id, $main->category_id, $main->brand, 1, $line['price'], $line['promo'], false, $line['cost'])];
                }
            }
        } elseif ($view->unitKopecks !== null && $view->productActions->hasCartButton()) {
            $mains[0] = $this->shapes('m', $main, $view->variant, $view->unitKopecks, $book, $mainParts);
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

            foreach ($mains as $variantId => $mainShapes) {
                if ($shown[$variantId] >= $limit) {
                    continue;
                }

                // The cheapest unit of the companion that gets the discount with this main unit.
                foreach ($units as $shapes) {
                    [$discount, $best] = $this->benefitRange($mainShapes, $shapes, $rules, $contexts);

                    if ($discount <= 0) {
                        continue;
                    }

                    $line = $shapes[0];
                    $mainPrice = $mainShapes[0]->unitPrice;
                    $shown[$variantId]++;
                    $lines[$variantId] = $line;
                    $perVariant[$variantId] = [
                        'price' => $prefix.Money::format($line->unitPrice),
                        'discounted' => $prefix.Money::format($line->unitPrice - $discount),
                        'together' => Money::format($mainPrice + $line->unitPrice - $discount),
                        'benefit' => __('discounts.together.'.($product->has_variants || $best > $discount ? 'benefit_from' : 'benefit'), ['sum' => Money::format($discount)]),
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
                    $more = ! $main->bundle_has_choice && $this->givesMore(array_map(fn (array $shapes): DiscountLine => $shapes[0], $mains), $companions, (int) $product->id, $lines[$variantId], $rules, $contexts);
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
     * The smallest and the largest discount on the companion over the ways both rows may look.
     *
     * @param  non-empty-list<DiscountLine>  $mains
     * @param  non-empty-list<DiscountLine>  $companions
     * @param  list<DiscountRuleData>  $rules
     * @param  non-empty-list<DiscountContext>  $contexts
     * @return array{int, int}
     */
    private function benefitRange(array $mains, array $companions, array $rules, array $contexts): array
    {
        $found = [];

        foreach ($mains as $main) {
            foreach ($companions as $companion) {
                $found[] = $this->togetherDiscount([$main, $companion], $rules, $contexts, 'c');
            }
        }

        return [min($found), max($found)];
    }

    /**
     * BT-05: whether the card of the main product offers this companion to this request, by the very calculation of the
     * block. BN-72: of a main bundle with a choice, for exactly the variants of the request.
     *
     * @param  array<int, int>  $choice  variant id by card id
     */
    public function cardOffers(Product $main, ?ProductVariant $variant, Product $companion, Request $request, array $choice = []): bool
    {
        $companions = $this->companions($main, $request);

        if ($companions['products'] === []) {
            return false;
        }

        $mainParts = $this->bundleAvailability->forView($main)->parts ?? [];
        // An incomplete or refused choice keeps the worst case; adding it is refused by the cart anyway.
        $mainParts = $choice === [] ? $mainParts : ($this->choice->resolve($mainParts, $choice) ?? $mainParts);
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
     * @return list<non-empty-list<DiscountLine>> units, each with every way its row may look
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
            // Fail closed: what a choice may cost or sum up to is not known.
            if ($product->bundle_has_choice && $this->needsParts() && BundleChoice::open($parts) === []) {
                return [];
            }

            $lines[] = $this->shapes('c', $product, $variant, $price, $book, $parts);
        }

        usort($lines, fn (array $a, array $b): int => [$a[0]->unitPrice, $a[0]->variantId] <=> [$b[0]->unitPrice, $b[0]->variantId]);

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
                'bi.bundle_id as part_bundle', 'bi.qty as part_qty', 'bi.product_id as part_product', 'bi.variant_id as part_variant',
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
        $choices = [];

        foreach ($rows as $row) {
            // BN-72: a bundle with a choice is read apart, with every variant it offers.
            if ($row->bundle_has_choice) {
                $choices[$row->id] = $row->id;

                continue;
            }

            $productId = $row->getAttribute('part_product');

            if ($productId === null) {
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

        // One query for all of them, and only while the discount depends on what a choice costs or sums up to.
        if ($choices !== [] && $this->bundles->choiceAllowed() && $this->needsParts()) {
            foreach ($this->choiceParts(array_values($choices)) as $bundleId => $own) {
                $parts[$bundleId] = $own;
            }
        }

        return [$rows->keyBy('id'), $parts];
    }

    /** Whether the discount of a bundle row depends on its parts: the purchase price floor or the «discounted» flag. */
    private function needsParts(): bool
    {
        return $this->auto->floor() === DiscountFloor::Cost || $this->bundles->countsAsDiscounted();
    }

    /**
     * BN-72, NF-161: the compositions of bundles with a choice, each choosable row open with its allowed variants. A
     * bundle with a row that offers nothing is left out.
     *
     * @param  non-empty-list<int>  $ids
     * @return array<int, list<BundlePart>> by bundle id
     */
    private function choiceParts(array $ids): array
    {
        $rows = DB::table('bundle_items as bi')
            ->join('products as cp', 'cp.id', '=', 'bi.product_id')
            ->leftJoin('product_variants as v', function ($join): void {
                $join->on('v.product_id', '=', 'bi.product_id')->where(fn ($on) => $on
                    ->whereColumn('v.id', 'bi.variant_id')
                    ->orWhere(fn ($open) => $open->where('bi.choice', '!=', BundleChoiceMode::None->value)
                        ->where('v.is_active', true)->whereNull('v.deleted_at')
                        ->where(fn ($allowed) => $allowed->where('bi.choice', BundleChoiceMode::Any->value)
                            ->orWhereExists(fn ($sub) => $sub->from('bundle_item_variants as e')->whereColumn('e.bundle_item_id', 'bi.id')->whereColumn('e.variant_id', 'v.id')))));
            })
            ->whereIn('bi.bundle_id', $ids)
            ->orderBy('bi.id')
            ->orderBy('v.sort_order')
            ->orderBy('v.id')
            ->get(['bi.id as row_id', 'bi.bundle_id', 'bi.product_id', 'bi.qty', 'bi.choice',
                'cp.final_price as card_final', 'cp.display_old_price as card_old', 'cp.cost_price as card_cost',
                'v.id as variant_id', 'v.final_price', 'v.display_old_price', 'v.cost_price']);
        $parts = [];
        $broken = [];

        foreach ($rows->groupBy('row_id') as $own) {
            $row = $own->first();
            $card = (new Product)->newFromBuilder([
                'id' => (int) $row->product_id, 'final_price' => $row->card_final,
                'display_old_price' => $row->card_old, 'cost_price' => $row->card_cost,
            ]);
            $options = [];

            foreach ($own as $one) {
                if ($one->variant_id !== null) {
                    $variant = (new ProductVariant)->newFromBuilder([
                        'id' => (int) $one->variant_id, 'product_id' => (int) $one->product_id, 'final_price' => $one->final_price,
                        'display_old_price' => $one->display_old_price, 'cost_price' => $one->cost_price,
                    ]);
                    $variant->setRelation('product', $card);
                    $options[] = new BundlePart((int) $one->product_id, (int) $one->variant_id, (int) $one->qty, 0, $card, $variant);
                }
            }

            $choice = BundleChoiceMode::from($row->choice);

            if ($choice->isOpen()) {
                $broken[$row->bundle_id] = ($broken[$row->bundle_id] ?? false) || $options === [];
                $parts[$row->bundle_id][] = new BundlePart((int) $row->product_id, null, (int) $row->qty, 0, $card, null, null, $choice, $options);
            } else {
                $parts[$row->bundle_id][] = $options[0] ?? new BundlePart((int) $row->product_id, null, (int) $row->qty, 0, $card, null);
            }
        }

        return array_diff_key($parts, array_filter($broken));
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
     * @param  list<non-empty-list<DiscountLine>>  $extras  units, each with every way its row may look
     * @param  list<DiscountRuleData>  $rules
     */
    private function wouldGive(DiscountRuleData $rule, array $lines, array $extras, array $rules, DiscountContext $context): bool
    {
        $gives = function (DiscountLine $extra) use ($rule, $lines, $rules, $context): bool {
            $result = $this->engine->evaluate([...$lines, $extra], $rules, $context);

            return $result->lineFor('c') > 0 && array_filter($result->rules, fn (AppliedRule $applied): bool => $applied->rule->id === $rule->id) !== [];
        };

        foreach ($extras as $shapes) {
            // BN-72: whatever the buyer chooses in a bundle.
            if (array_filter($shapes, fn (DiscountLine $line): bool => ! $gives($line)) === []) {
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
     * Every way the row of one unit may look in a cart: one, unless it is a bundle with a choosable row. Then the flag
     * «discounted» and the purchase price depend on the variants, and every pair of their extremes is returned (the
     * cheapest and the dearest sum, the lowest and the highest cost): no choice gives less than the least of these.
     *
     * @param  list<BundlePart>  $parts
     * @return non-empty-list<DiscountLine>
     */
    private function shapes(string $key, Product $product, ?ProductVariant $variant, int $price, ?PriceBook $book, array $parts): array
    {
        if ($variant !== null || BundleChoice::open($parts) === []) {
            return [$this->line($key, $product, $variant, $price, $book, $parts)];
        }

        $group = $this->viewer->group();
        $priced = $this->prices->hasData($group);
        // The cheapest and the dearest composition at the viewer's prices, the lowest and the highest purchase price.
        $sums = [0, 0];
        $least = 0;
        $most = 0;
        $unknownCost = false;

        foreach ($parts as $part) {
            $own = [];
            $costs = [];

            foreach ($part->isOpen() ? $part->options : [$part] as $option) {
                $own[] = $priced
                    ? $this->bundlePricer->viewerSum([$option], $this->prices, $group, $book)[0]
                    : (int) $this->bundlePricer->retailSum([$option]);
                $cost = $this->bundlePricer->cost([$option]);

                if ($cost === null) {
                    $unknownCost = true;
                } else {
                    $costs[] = $cost;
                }
            }

            $sums = [$sums[0] + min($own ?: [0]), $sums[1] + max($own ?: [0])];
            $least = $costs === [] || $least === null ? null : $least + min($costs);
            $most = $costs === [] || $most === null ? null : $most + max($costs);
        }

        // A composition with an unknown cost has no floor: the known extremes are what may cut the discount.
        $costs = array_unique([$unknownCost ? null : $least, $most], SORT_REGULAR);
        // CP-04: a bundle sold at a contract price is discounted whatever it sums up to.
        $contract = $this->prices->for($product, $group, $book)->source === PriceSource::Contract;
        $flags = match (true) {
            $contract => [true],
            $this->bundles->countsAsDiscounted() => array_unique([$sums[0] > $price, $sums[1] > $price]),
            default => [false],
        };
        $shapes = [];

        foreach ($flags as $discounted) {
            foreach ($costs as $cost) {
                $shapes[] = new DiscountLine($key, (int) $product->id, null, $product->category_id, $product->brand, 1, $price, $discounted, false, $cost);
            }
        }

        return $shapes;
    }

    /**
     * One unit as a row of the engine, with the price, purchase price and promotion flag of the same row in a cart.
     *
     * @param  list<BundlePart>  $parts  of a bundle, empty when the discount does not need them
     */
    private function line(string $key, Product $product, ?ProductVariant $variant, int $price, ?PriceBook $book, array $parts): DiscountLine
    {
        $group = $this->viewer->group();
        $viewerPrice = $this->prices->for($variant ?? $product, $group, $book);
        $contract = $viewerPrice->source === PriceSource::Contract;

        if ($variant === null && $product->isBundle()) {
            $cost = $this->bundlePricer->cost($parts);
            $discounted = false;

            if ($this->bundles->countsAsDiscounted()) {
                // A group without own prices pays the retail sum the card holds; that one counts the base variants, so of
                // a choice it is the sum of the chosen ones.
                $sum = match (true) {
                    $parts !== [] && $this->prices->hasData($group) => $this->bundlePricer->viewerSum($parts, $this->prices, $group, $book)[0],
                    $parts !== [] && $product->bundle_has_choice => (int) $this->bundlePricer->retailSum($parts),
                    default => Money::fromRubles((string) ($product->bundle_parts_price ?? '0')),
                };
                $discounted = $sum > $price;
            }

            $discounted = $discounted || $contract;
        } else {
            $own = $variant->cost_price ?? $product->cost_price;
            $cost = $own === null ? null : Money::fromRubles((string) $own);
            $old = $viewerPrice->oldPrice;
            // CP-04: a contract price is a discounted position.
            $discounted = $contract || ($old !== null && $old > $price);
        }

        return new DiscountLine($key, (int) $product->id, $variant?->id, $product->category_id, $product->brand, 1, $price,
            $discounted, false, $cost);
    }
}
