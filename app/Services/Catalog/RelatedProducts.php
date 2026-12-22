<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\ProductRelationType;
use App\Models\Product;
use App\Models\ProductRelation;
use App\Settings\CatalogSettings;
use App\Settings\SalesSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The products shown around a product (RL-01, RL-04…RL-06, D-223).
 *
 * Only id lists are cached, one entry for all groups; visibility is applied when the products are loaded
 * ({@see Product::scopeStorefront()}) and prices are resolved by the caller through {@see ProductPresenter}.
 */
final class RelatedProducts
{
    public const LIMIT = 8;

    public const CART_LIMIT = 4;

    /** RL-06: how many cart positions give their links. */
    public const CART_POSITIONS = 20;

    public const AUTO_CANDIDATES = 24;

    /** RL-05: fewer «similar» than this are completed by the SF-35 rule. */
    public const MIN_SIMILAR = 4;

    private const FALLBACK_CANDIDATES = 16;

    private const CACHE_TTL = 21600;

    public function __construct(
        private readonly CatalogSettings $settings,
        private readonly SalesSettings $sales,
    ) {}

    public static function cacheKey(int $productId): string
    {
        return 'related:'.$productId.':'.CatalogVersion::current();
    }

    /**
     * Blocks of a product page, only visible products of the current viewer's group. A product shown in «bought
     * together» is not repeated in «similar». At a warm cache: one query for the products, one for their photos.
     *
     * @return array{bought_together: list<Product>, similar: list<Product>}
     */
    public function forProduct(Product $product): array
    {
        $ids = $this->ids($product);
        $bought = $this->settings->bought_together_enabled ? $ids['bought_together'] : [];
        // The reserve is loaded with the rest: whether it is needed is only known after the visibility rules.
        $loaded = $this->load([...$bought, ...$ids['similar'], ...$ids['fallback']]);
        $together = array_slice($this->inStockFirst($this->pick($bought, $loaded)), 0, self::LIMIT);
        $shown = array_map(fn (Product $item): int => $item->id, $together);
        $similar = $this->pick(array_values(array_diff($ids['similar'], $shown)), $loaded);

        if (count($similar) < self::MIN_SIMILAR) {
            $similar = [...$similar, ...$this->pick(array_values(array_diff($ids['fallback'], $ids['similar'], $shown)), $loaded)];
        }

        $similar = array_slice($this->inStockFirst($similar), 0, self::LIMIT);
        (new Collection([...$together, ...$similar]))->load('mainImage');

        return ['bought_together' => $together, 'similar' => $similar];
    }

    /**
     * «С этим покупают» of the cart page (RL-06): the manual links of the first positions, without what is in the cart.
     *
     * @param  list<int>  $cartProductIds  product ids of the cart positions in their order
     * @return list<Product>
     */
    public function forCart(array $cartProductIds): array
    {
        if (! $this->settings->cart_related_enabled || $cartProductIds === []) {
            return [];
        }

        $sources = array_values(array_unique(array_slice($cartProductIds, 0, self::CART_POSITIONS)));
        $position = array_flip($sources);

        $rows = Product::query()
            ->storefront()
            ->join('product_relations', 'product_relations.related_product_id', '=', 'products.id')
            ->whereIn('product_relations.product_id', $sources)
            ->where('product_relations.type', ProductRelationType::BoughtTogether->value)
            ->whereNotIn('products.id', array_values(array_unique($cartProductIds)))
            ->select('products.*', 'product_relations.product_id as relation_source', 'product_relations.sort_order as relation_order')
            ->with('mainImage')
            ->get()
            ->all();

        usort($rows, fn (Product $a, Product $b): int => [$position[(int) $a->getAttribute('relation_source')], (int) $a->getAttribute('relation_order'), $a->id]
            <=> [$position[(int) $b->getAttribute('relation_source')], (int) $b->getAttribute('relation_order'), $b->id]);

        $unique = [];

        foreach ($rows as $row) {
            $unique[$row->id] ??= $row;
        }

        return array_slice($this->inStockFirst(array_values($unique)), 0, self::CART_LIMIT);
    }

    /**
     * The cached id lists: manual «bought together», «similar» (manual, then automatic) and the SF-35 reserve.
     *
     * @return array{bought_together: list<int>, similar: list<int>, fallback: list<int>}
     */
    public function ids(Product $product): array
    {
        /** @var array{bought_together: list<int>, similar: list<int>, fallback: list<int>} */
        return Cache::remember(self::cacheKey($product->id), self::CACHE_TTL, fn (): array => $this->build($product));
    }

    /**
     * @return array{bought_together: list<int>, similar: list<int>, fallback: list<int>}
     */
    private function build(Product $product): array
    {
        $bought = [];
        $similar = [];

        $links = ProductRelation::query()
            ->where('product_id', $product->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['related_product_id', 'type']);

        foreach ($links as $link) {
            if ($link->type === ProductRelationType::BoughtTogether) {
                $bought[] = (int) $link->related_product_id;
            } else {
                $similar[] = (int) $link->related_product_id;
            }
        }

        $fallback = [];

        if ($this->settings->auto_similar_enabled) {
            $excluded = [$product->id, ...$bought, ...$similar];
            $similar = [...$similar, ...$this->bySharedValues($product, $excluded)];
            $fallback = $this->sameCategory($product, $excluded);
        }

        return ['bought_together' => $bought, 'similar' => $similar, 'fallback' => $fallback];
    }

    /**
     * RL-04: products of the same category ranked by the number of shared list values; one grouped query.
     *
     * @param  list<int>  $excluded
     * @return list<int>
     */
    private function bySharedValues(Product $product, array $excluded): array
    {
        return Product::query()
            ->join('product_attribute_values as candidate_values', 'candidate_values.product_id', '=', 'products.id')
            ->join('product_attribute_values as own_values', function ($join) use ($product): void {
                $join->on('own_values.attribute_value_id', '=', 'candidate_values.attribute_value_id')
                    ->on('own_values.attribute_id', '=', 'candidate_values.attribute_id')
                    ->where('own_values.product_id', '=', $product->id);
            })
            ->where('products.category_id', $product->category_id)
            ->where('products.is_active', true)
            ->whereNotIn('products.id', $excluded)
            ->groupBy('products.id', 'products.sort_order', 'products.created_at')
            ->orderByRaw('COUNT(*) DESC')
            ->orderBy('products.sort_order')
            ->orderByDesc('products.created_at')
            ->orderByDesc('products.id')
            ->limit(self::AUTO_CANDIDATES)
            ->pluck('products.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The SF-35 rule: active products of the category in the shop's order.
     *
     * @param  list<int>  $excluded
     * @return list<int>
     */
    private function sameCategory(Product $product, array $excluded): array
    {
        return Product::query()
            ->where('category_id', $product->category_id)
            ->where('is_active', true)
            ->whereNotIn('id', $excluded)
            ->orderBy('sort_order')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::FALLBACK_CANDIDATES)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, Product> the visible ones by id
     */
    private function load(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $loaded = [];

        foreach (Product::query()->storefront()->whereKey(array_values(array_unique($ids)))->get() as $product) {
            $loaded[$product->id] = $product;
        }

        return $loaded;
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, Product>  $loaded
     * @return list<Product>
     */
    private function pick(array $ids, array $loaded): array
    {
        $products = [];

        foreach ($ids as $id) {
            if (isset($loaded[$id])) {
                $products[] = $loaded[$id];
            }
        }

        return $products;
    }

    /**
     * RL-05: products that can be had come first, the order is kept otherwise.
     *
     * @param  list<Product>  $products
     * @return list<Product>
     */
    private function inStockFirst(array $products): array
    {
        if (! $this->sales->stock_tracking) {
            return $products;
        }

        $out = fn (Product $product): bool => ($product->availableQty() ?? 1) <= 0;

        return [
            ...array_values(array_filter($products, fn (Product $product): bool => ! $out($product))),
            ...array_values(array_filter($products, $out)),
        ];
    }
}
