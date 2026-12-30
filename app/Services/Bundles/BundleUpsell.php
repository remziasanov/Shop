<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceMode;
use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\ProductView;
use App\Services\Pricing\PriceBook;
use App\Settings\CatalogSettings;
use App\Settings\SalesSettings;
use App\Support\Money;

/**
 * BN-26: «Выгоднее в комплекте» on the page of a product that is part of bundles. Two queries (the bundles, their
 * photos), none while the setting is off or no bundle exists. Availability and price are the cached columns of the cards
 * (BN-13, BN-18), as in any list.
 */
final class BundleUpsell
{
    public const LIMIT = 3;

    /** The most variants of a card that are looked up (one branch of the query each). */
    public const VARIANTS = 30;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly CatalogSettings $settings,
        private readonly ProductPresenter $presenter,
        private readonly SalesSettings $sales,
    ) {}

    public function enabled(): bool
    {
        return $this->features->active() && $this->settings->bundle_show_on_parts;
    }

    /**
     * The sellable bundles with the product that save something, the greatest benefit first; for a card with variants
     * every variant gets its own first {@see LIMIT}.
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

        // At most LIMIT rows are read for the card, or for each of its variants, in one query.
        $first = null;

        foreach ($variantIds === null ? [null] : array_slice($variantIds, 0, self::VARIANTS) as $variantId) {
            $query = Product::query()
                ->storefront()
                ->join('bundle_items', 'bundle_items.bundle_id', '=', 'products.id')
                ->where('bundle_items.product_id', $product->id)
                // BN-63: a choosable row of the card serves every variant of it.
                ->where(fn ($query) => $variantId === null
                    ? $query->whereNull('bundle_items.variant_id')
                    : $query->where('bundle_items.variant_id', $variantId)->orWhere('bundle_items.choice', '!=', BundleChoiceMode::None->value))
                ->where('products.kind', ProductKind::Bundle->value)
                ->whereNull('products.bundle_issue')
                // BN-56: a bundle with a choice only while the choice works, whatever its cache says.
                ->when(! $this->features->choiceAllowed(), fn ($query) => $query->where('products.bundle_has_choice', false))
                // «Под заказ» and a shop without stock accounting sell a bundle whatever its cached stock says; the cards
                // drop what has no way to buy.
                ->when($this->sales->stock_tracking && ! $this->sales->allow_backorder, fn ($query) => $query
                    ->where(fn ($query) => $query->whereNull('products.stock_qty')->orWhereColumn('products.stock_qty', '>', 'products.reserved_qty')))
                // Only a bundle that saves something; the greatest retail benefit of the cached columns first.
                ->whereColumn('products.bundle_parts_price', '>', 'products.final_price')
                ->select('products.*')
                ->selectRaw(($variantId === null ? 'null' : (string) $variantId).' as part_variant')
                ->orderByRaw('products.bundle_parts_price - products.final_price desc')
                ->orderBy('products.id')
                ->limit(self::LIMIT);

            if ($first === null) {
                $first = $query;
            } else {
                $first->unionAll($query->toBase());
            }
        }

        $rows = $first?->with('mainImage')->get() ?? [];

        $bundles = [];
        $uses = [];

        foreach ($rows as $row) {
            $bundles[$row->id] ??= $row;
            $uses[$row->id][] = $row->getAttribute('part_variant') === null ? null : (int) $row->getAttribute('part_variant');
        }

        // The union keeps no order of its own.
        $benefit = fn (Product $bundle): int => Money::fromRubles((string) $bundle->bundle_parts_price) - Money::fromRubles((string) $bundle->final_price);
        uasort($bundles, fn (Product $a, Product $b): int => $benefit($b) <=> $benefit($a) ?: $a->id <=> $b->id);

        $shown = [];

        foreach ($variantIds === null ? [] : $uses as $id => $variants) {
            $shown[$id] = array_values(array_filter($variants, fn (?int $variant): bool => $variant !== null));
        }

        return ['products' => array_values($bundles), 'variants' => $shown];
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
