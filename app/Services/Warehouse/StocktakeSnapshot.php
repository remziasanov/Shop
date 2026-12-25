<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stocktake;
use App\Services\Bundles\BundleFeatures;
use App\Services\Catalog\CategoryTree;
use App\Services\Variants\VariantLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The snapshot of a stocktake (IV-03…IV-05): for every unit of the scope the book stock, the quantity in unshipped
 * orders and the journal mark. Lines are created in chunks of 500; every chunk is a transaction that locks its units,
 * so the three figures belong to one moment.
 */
final class StocktakeSnapshot
{
    public const CHUNK = 500;

    /** IV-04: up to this many units the snapshot is taken in the request, more go to the queue. */
    public const REQUEST_LIMIT = 5000;

    /** `progress_cursor` above this is in the variant phase: offset + variant id. */
    private const VARIANT_PHASE = 1 << 40;

    public function __construct(
        private readonly CategoryTree $tree,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * Units with stock tracking in the scope of the document.
     */
    public function countUnits(Stocktake $stocktake): int
    {
        return $this->products($stocktake)->count() + $this->variants($stocktake)->count();
    }

    /**
     * Create lines until the deadline. True when the snapshot is complete (or there is nothing left to do).
     */
    public function step(int $stocktakeId, ?float $deadline = null): bool
    {
        do {
            $stocktake = Stocktake::query()->find($stocktakeId);

            // A file is being read by another chain: the snapshot is over.
            if ($stocktake === null || $stocktake->status !== StocktakeStatus::Loading || $stocktake->file_path !== null) {
                return true;
            }

            // The ids are read outside the transaction: a plain read inside it would fix the REPEATABLE READ view
            // before the units are locked.
            $cursor = $stocktake->progress_cursor;
            $productIds = [];
            $variantIds = [];

            if ($cursor < self::VARIANT_PHASE) {
                $productIds = $this->products($stocktake)->where('products.id', '>', $cursor)
                    ->orderBy('products.id')->limit(self::CHUNK)->pluck('products.id')->all();
                $next = $productIds === [] ? self::VARIANT_PHASE : (int) end($productIds);
            } else {
                $variantIds = $this->variants($stocktake)->where('product_variants.id', '>', $cursor - self::VARIANT_PHASE)
                    ->orderBy('product_variants.id')->limit(self::CHUNK)->pluck('product_variants.id')->all();
                $next = $variantIds === [] ? null : self::VARIANT_PHASE + (int) end($variantIds);
            }

            $parentIds = $this->parents($variantIds);

            $done = DB::transaction(function () use ($stocktakeId, $cursor, $next, $productIds, $variantIds, $parentIds): bool {
                $locked = Stocktake::query()->lockForUpdate()->find($stocktakeId);

                if ($locked === null || $locked->status !== StocktakeStatus::Loading) {
                    return true;
                }

                if ($locked->progress_cursor !== $cursor) {
                    // Another runner did this chunk.
                    return false;
                }

                $rows = $this->lines($locked, $productIds, $variantIds, $parentIds);

                if ($rows !== []) {
                    DB::table('stocktake_items')->insert($rows);
                }

                $locked->progress_done += count($rows);
                $locked->lines_total += count($rows);
                $locked->progress_at = now();
                $locked->error = null;

                if ($next === null) {
                    $locked->status = StocktakeStatus::Draft;
                } else {
                    $locked->progress_cursor = $next;
                }

                $locked->save();

                return $next === null;
            }, 3);

            if ($done) {
                return true;
            }
        } while ($deadline === null || microtime(true) < $deadline);

        return false;
    }

    /**
     * The cards of the variants (`product_id` of a variant never changes). Not to be called inside the transaction
     * that locks the units: a plain read would fix its view before the locks.
     *
     * @param  list<int>  $variantIds
     * @return list<int>
     */
    public function parents(array $variantIds): array
    {
        return $variantIds === [] ? [] : array_values(array_unique(array_map(intval(...), DB::table('product_variants')->whereIn('id', $variantIds)->pluck('product_id')->all())));
    }

    /**
     * Current figures of the given units, locked. Call inside a transaction after the document row is locked and
     * before any plain read. Units that are gone, deleted or untracked give no row.
     *
     * @param  list<int>  $productIds  products without variants
     * @param  list<int>  $variantIds
     * @param  list<int>  $parentIds  {@see parents()} of the variants, read before the transaction
     * @return list<array<string, mixed>> rows of `stocktake_items`
     */
    public function lines(Stocktake $stocktake, array $productIds, array $variantIds, array $parentIds): array
    {
        if ($productIds === [] && $variantIds === []) {
            return [];
        }

        $products = Product::query()->whereKey(array_values(array_unique([...$productIds, ...$parentIds])))
            ->orderBy('id')->lockForUpdate()->get(['id', 'sku', 'name', 'stock_qty', 'has_variants'])->keyBy('id');
        $variants = $variantIds === [] ? new Collection : ProductVariant::query()->whereKey($variantIds)
            ->orderBy('id')->lockForUpdate()->get(['id', 'product_id', 'sku', 'stock_qty']);

        $simple = [];

        foreach ($productIds as $id) {
            $product = $products->get($id);

            if ($product !== null && ! $product->has_variants && $product->stock_qty !== null) {
                $simple[] = $product;
            }
        }

        $variants = $variants->filter(fn (ProductVariant $variant): bool => $variant->stock_qty !== null && $products->has($variant->product_id));
        $inProducts = [];
        $inVariants = [];

        if ($stocktake->include_open_orders) {
            $inProducts = $this->inOrders(array_map(fn (Product $product): int => $product->id, $simple), 'product_id');
            $inVariants = $this->inOrders($variants->pluck('id')->all(), 'variant_id');
        }

        $mark = (int) DB::table('stock_movements')->max('id');
        $labels = $this->labels->forMany($variants);
        $rows = [];

        foreach ($simple as $product) {
            $rows[] = $this->row($stocktake, $product->id, null, $product->sku, $product->name, null, (int) $product->stock_qty, $inProducts[$product->id] ?? 0, $mark);
        }

        foreach ($variants as $variant) {
            $card = $products->get($variant->product_id);
            // Never null for a variant line: it tells a deleted variant (variant_id set to null) from a product.
            $rows[] = $this->row($stocktake, $variant->product_id, $variant->id, $variant->sku, (string) $card?->name, mb_substr($labels[$variant->id] ?? '', 0, 150), (int) $variant->stock_qty, $inVariants[$variant->id] ?? 0, $mark);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Stocktake $stocktake, int $productId, ?int $variantId, string $sku, string $name, ?string $label, int $book, int $inOrders, int $mark): array
    {
        return [
            'stocktake_id' => $stocktake->id,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'sku' => mb_substr($sku, 0, 100),
            'name' => mb_substr($name, 0, 500),
            'variant_label' => $label,
            'book_qty' => $book,
            'in_orders_qty' => $inOrders,
            'journal_mark' => $mark,
        ];
    }

    /**
     * IV-05: the lines of orders that are not shipped yet. Reservations hold no book stock and are not counted.
     */
    public static function openOrderItems(): QueryBuilder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.type', OrderType::Order->value)
            ->whereIn('orders.status', [OrderStatus::New->value, OrderStatus::Confirmed->value, OrderStatus::Ready->value])
            ->whereNull('orders.deleted_at');
    }

    /**
     * IV-05: pieces of orders that have left the book stock but not the shelf, one query per chunk.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function inOrders(array $ids, string $column): array
    {
        if ($ids === []) {
            return [];
        }

        return self::openOrderItems()
            ->whereIn('order_items.'.$column, $ids)
            ->when($column === 'product_id', fn ($query) => $query->whereNull('order_items.variant_id'))
            ->groupBy('order_items.'.$column)
            ->selectRaw('order_items.'.$column.' as unit_id, sum(order_items.stock_applied_qty) as qty')
            ->pluck('qty', 'unit_id')
            ->map(fn (mixed $qty): int => (int) $qty)
            ->all();
    }

    /**
     * @return Builder<Product>
     */
    private function products(Stocktake $stocktake): Builder
    {
        $query = Product::query()->where('products.has_variants', false)->whereNotNull('products.stock_qty');
        app(BundleFeatures::class)->excludeBundles($query, 'products.kind');

        return $this->inScope($query, $stocktake);
    }

    /**
     * @return Builder<ProductVariant>
     */
    private function variants(Stocktake $stocktake): Builder
    {
        $query = ProductVariant::query()->whereNotNull('product_variants.stock_qty')->whereHas('product', function (Builder $product) use ($stocktake): void {
            $product->withoutTrashed()->where('has_variants', true);
            $this->inScope($product, $stocktake);
        });

        return $query;
    }

    /**
     * @template T of Builder
     *
     * @param  T  $products
     * @return T
     */
    private function inScope(Builder $products, Stocktake $stocktake): Builder
    {
        if ($stocktake->scope === StocktakeScope::Categories) {
            $ids = [];

            foreach ($stocktake->category_ids ?? [] as $id) {
                array_push($ids, ...$this->tree->descendantIds((int) $id));
            }

            $products->whereIn('products.category_id', array_values(array_unique($ids)));
        }

        return $products;
    }
}
