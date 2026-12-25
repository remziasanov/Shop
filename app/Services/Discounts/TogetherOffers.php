<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Bundles\BundleFeatures;
use App\Services\Cart\CartService;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\ProductView;
use App\Services\Orders\OrderChannelResolver;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\ViewerPrices;
use App\Services\Sales\AvailabilityService;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Http\Request;

/**
 * BT-04…BT-06: what «Купите вместе» offers to the buyer: the block of a main product, the check behind «Добавить оба» and
 * the hint of the cart. Every price and discount is calculated here; the rules come from the cache of DS-13, so a product
 * without a matching rule costs no query.
 */
final class TogetherOffers
{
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
     * The visible companion cards of a main product with their first photo, and whether the main product is already in
     * the visitor's cart (asked in the same query). No query without a matching rule; two with one.
     *
     * @return array{products: list<Product>, rules: array<int, DiscountRuleData>, mainInCart: bool}
     */
    public function companions(Product $main, Request $request): array
    {
        $rules = $this->offered($main);

        if ($rules === []) {
            return ['products' => [], 'rules' => [], 'mainInCart' => false];
        }

        $query = Product::query()->storefront()->whereKey(array_keys($rules))->with('mainImage');
        $inCart = $this->carts->visitorItems($request);

        if ($inCart !== null) {
            $query->addSelect(['main_in_cart' => $inCart->selectRaw('1')->where('cart_items.product_id', $main->id)->limit(1)]);
        }

        $loaded = $query->get()->keyBy('id');
        $products = [];

        foreach (array_keys($rules) as $id) {
            $product = $loaded->get($id);

            if ($product !== null) {
                $products[] = $product;
            }
        }

        return ['products' => $products, 'rules' => $rules, 'mainInCart' => (bool) $loaded->first()?->getAttribute('main_in_cart')];
    }

    /**
     * BT-04: the offers of the block. A companion that cannot be bought, or whose pair would get no discount, is left
     * out; the discount is the one the engine of the cart gives to exactly one pair.
     *
     * @param  array{products: list<Product>, rules: array<int, DiscountRuleData>, mainInCart: bool}  $companions
     * @return array{mainInCart: bool, offers: list<array<string, mixed>>}|null
     */
    public function block(Product $main, ProductView $view, array $companions, ?PriceBook $book): ?array
    {
        if ($companions['products'] === [] || $view->priceOnRequest || $view->unitKopecks === null || ! $view->productActions->hasCartButton()) {
            return null;
        }

        $group = $this->viewer->group();
        $cards = [];

        foreach ($companions['products'] as $product) {
            if ($product->has_variants) {
                $cards[] = $product->id;
            }
        }

        // VR-08: the group's own range of the variant prices; one query, only for a group with price data.
        $ranges = $cards !== [] && $this->prices->hasData($group) ? $this->prices->variantRanges($cards, $group) : [];
        $variant = $view->variant;
        $mainLine = $this->line('m', $main, $variant, $view->unitKopecks, $view->oldPrice !== null);
        $context = $this->context();
        $offers = [];

        foreach ($companions['products'] as $product) {
            if (count($offers) === $this->feature->cardLimit()) {
                break;
            }

            $card = $this->presenter->present($product, false, null, null, $book, $ranges);
            $price = $product->has_variants ? ($ranges[$product->id]['min'] ?? Money::fromRubles((string) $product->final_price)) : $card->unitKopecks;

            if ($card->priceOnRequest || $price === null || $card->productActions->cartKind($this->sales->reservation_via_cart) === null) {
                continue;
            }

            $rule = $companions['rules'][$product->id];
            $line = $this->line('c', $product, null, $price, $this->isDiscounted($product, $price, $book));
            $discount = $this->engine->evaluate([$mainLine, $line], [$rule], $context)->lineFor('c');

            if ($discount <= 0) {
                continue;
            }

            $offers[] = [
                'id' => (int) $product->id,
                'name' => $product->name,
                'url' => $card->url,
                'image' => $card->image,
                'placeholder' => $card->placeholderUrl,
                'age' => $card->age,
                'from' => $product->has_variants,
                'price' => Money::format($price),
                'discounted' => Money::format($price - $discount),
                'discountedKopecks' => $price - $discount,
                'together' => Money::format($view->unitKopecks + $price - $discount),
                'benefit' => Money::format($discount),
            ];
        }

        return $offers === [] ? null : ['mainInCart' => $companions['mainInCart'], 'offers' => $offers];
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
        $group = $this->viewer->group();
        $book = $this->prices->preload($products->values(), $group);
        $hints = [];

        foreach ($wanted as $rule) {
            if (count($hints) === self::CART_HINTS) {
                break;
            }

            foreach ($rule->companionIds as $id) {
                $product = $products->get($id);

                if ($product === null || $product->price_on_request || $this->availability->actionsFor($product)->cartKind($this->sales->reservation_via_cart) === null) {
                    continue;
                }

                $price = $this->prices->for($product, $group, $book)->unit;
                $extra = $this->line('hint', $product, null, $price, $this->isDiscounted($product, $price, $book));
                $result = $this->engine->evaluate([...$lines, $extra], $rules, $context);

                if ($result->lineFor('hint') <= 0 || array_filter($result->rules, fn (AppliedRule $applied): bool => $applied->rule->id === $rule->id) === []) {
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

    /** @return list<DiscountRuleData> the «together» rules this viewer is shown now */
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
        $channel ??= $this->channels->resolve(null);
        $now = now()->getTimestamp();

        return array_values(array_filter($rules, fn (DiscountRuleData $rule): bool => $rule->showHint && $rule->hasTargets()
            && $rule->isLiveAt($now) && $rule->hasChannel($channel) && in_array($groupId, $rule->groupIds, true)));
    }

    private function context(): DiscountContext
    {
        return $this->auto->context((int) $this->viewer->group()->id, $this->channels->resolve(null));
    }

    /** PM-05, BN-21: whether the engine treats the unit as one on promotion (a variant card by its cheapest variant). */
    private function isDiscounted(Product $product, int $price, ?PriceBook $book): bool
    {
        if ($product->isBundle()) {
            return $this->bundles->countsAsDiscounted() && $product->bundle_parts_price !== null && Money::fromRubles($product->bundle_parts_price) > $price;
        }

        $old = $this->prices->for($product, $this->viewer->group(), $book)->oldPrice;

        return $old !== null && $old > $price;
    }

    private function line(string $key, Product $product, ?ProductVariant $variant, int $price, bool $discounted): DiscountLine
    {
        $cost = $variant->cost_price ?? $product->cost_price;

        return new DiscountLine($key, (int) $product->id, $variant?->id, $product->category_id, $product->brand, 1, $price,
            $discounted, false, $cost === null ? null : Money::fromRubles((string) $cost));
    }
}
