<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\ProductView;
use App\Services\Pricing\PriceBook;
use App\Settings\CatalogSettings;
use App\Support\Money;

/**
 * BN-26: «Выгоднее в комплекте» on the page of a product that is part of bundles. Two queries (the bundles, their
 * photos), none while the setting is off or no bundle exists. Availability and price are the cached columns of the cards
 * (BN-13, BN-18), as in any list.
 */
final class BundleUpsell
{
    public const LIMIT = 3;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly CatalogSettings $settings,
        private readonly ProductPresenter $presenter,
    ) {}

    public function enabled(): bool
    {
        return $this->features->active() && $this->settings->bundle_show_on_parts;
    }

    /**
     * The sellable bundles with the product, the greatest benefit first; for a card with variants every variant gets its
     * own first {@see LIMIT}.
     *
     * @param  list<int>|null  $variantIds  the variants of the card's picker, null for a card without them
     * @return array{products: list<Product>, variants: array<int, list<int>>} `variants`: bundle id => variants of the
     *                                                                         page it is shown for
     */
    public function find(Product $product, ?array $variantIds): array
    {
        if ($product->isBundle() || ! $this->enabled()) {
            return ['products' => [], 'variants' => []];
        }

        $rows = Product::query()
            ->storefront()
            ->join('bundle_items', 'bundle_items.bundle_id', '=', 'products.id')
            ->where('bundle_items.product_id', $product->id)
            ->where('products.kind', ProductKind::Bundle->value)
            ->whereNull('products.bundle_issue')
            ->where(fn ($query) => $query->whereNull('products.stock_qty')->orWhereColumn('products.stock_qty', '>', 'products.reserved_qty'))
            ->select('products.*', 'bundle_items.variant_id as part_variant')
            ->with('mainImage')
            ->get();

        $bundles = [];
        $uses = [];

        foreach ($rows as $row) {
            $bundles[$row->id] ??= $row;
            $uses[$row->id][] = $row->getAttribute('part_variant') === null ? null : (int) $row->getAttribute('part_variant');
        }

        // The retail benefit of the cached columns orders the tiles.
        $benefit = fn (Product $bundle): int => $bundle->bundle_parts_price === null ? 0
            : Money::fromRubles($bundle->bundle_parts_price) - Money::fromRubles((string) $bundle->final_price);
        uasort($bundles, fn (Product $a, Product $b): int => $benefit($b) <=> $benefit($a) ?: $a->id <=> $b->id);

        if ($variantIds === null) {
            return ['products' => array_values(array_slice($bundles, 0, self::LIMIT, true)), 'variants' => []];
        }

        $shown = [];

        foreach ($variantIds as $variantId) {
            $fitting = array_keys(array_filter($bundles, fn (Product $bundle): bool => in_array($variantId, $uses[$bundle->id], true)));

            foreach (array_slice($fitting, 0, self::LIMIT) as $id) {
                $shown[$id][] = $variantId;
            }
        }

        return ['products' => array_values(array_intersect_key($bundles, $shown)), 'variants' => $shown];
    }

    /**
     * @param  array{products: list<Product>, variants: array<int, list<int>>}  $found
     * @return list<array{card: ProductView, variants: list<int>|null}>
     */
    public function cards(array $found, ?PriceBook $book): array
    {
        if ($found['products'] === []) {
            return [];
        }

        $cards = [];

        foreach ($this->presenter->many($found['products'], book: $book) as $card) {
            // A tile that offers no way to buy is not «available».
            if ($card->productActions->hasCartButton() || $card->productActions->hasReservationButton()) {
                $cards[] = ['card' => $card, 'variants' => $found['variants'][$card->product->id] ?? null];
            }
        }

        return $cards;
    }
}
