<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\OrderType;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Exceptions\EditStockShortageException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockOperationException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Services\Bundles\BundleAggregator;
use App\Services\Home\HomePageRenderer;
use App\Services\Variants\VariantAggregator;
use App\Settings\SalesSettings;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The only place that changes `stock_qty` / `reserved_qty` of products and variants (D-046, TZ 4, VR-06).
 *
 * The unit of stock is a {@see Stockable}: a product without variants or one variant (an order item with `variant_id`).
 * Every operation runs in a DB transaction and locks, always in this order (19.5, no deadlocks): the order row, the
 * affected product rows by ascending id (also the cards of variants: this serializes purchases inside one card and keeps
 * its aggregates consistent), the affected variant rows by ascending id, and lastly the promo code row (stage 13, only
 * when a promo is applied or released). The figures are re-read from the locked rows. The `orders.stock_applied` flag
 * makes every operation idempotent: applying twice does nothing. Afterwards the aggregates of the affected cards with
 * variants are rolled up in the same transaction ({@see VariantAggregator}).
 *
 * Stock is processed only for products with `stock_qty IS NOT NULL`. When stock tracking is switched off in the
 * settings nothing is deducted, held or flagged. Returning / releasing / completing follow the order's own
 * `stock_applied` flag (a fact recorded at creation) so a request created while tracking was on is still
 * settled correctly after tracking is switched off.
 *
 * Quantities never go below zero. Callers must not write the two columns directly.
 *
 * Every change of the two columns of a unit is recorded by {@see StockJournal} in the same transaction, in one INSERT
 * per operation (SJ-01, SJ-03), whatever the switches say. Each writing method takes an optional {@see StockContext}
 * with what only the caller knows (SJ-05).
 */
final class StockService
{
    public function __construct(
        private readonly SalesSettings $settings,
        private readonly VariantAggregator $aggregator,
        private readonly StockJournal $journal,
    ) {}

    public function trackingEnabled(): bool
    {
        return $this->settings->stock_tracking;
    }

    /**
     * Sellable quantity: stock_qty - reserved_qty, never below zero; null when stock is not tracked
     * (by the shop or for this unit). Reads the given model, take a fresh one for a decision.
     */
    public function available(Stockable $stockable): ?int
    {
        if (! $this->settings->stock_tracking) {
            return null;
        }

        $available = $stockable->availableQty();

        return $available === null ? null : max($available, 0);
    }

    /**
     * Absolute stock value for import / admin edits (null = stop tracking this unit). Always applied,
     * regardless of the shop-level tracking switch (it is catalog data). Keeps the passed model in sync.
     * The stock of a card with variants is an aggregate and cannot be set.
     *
     * @throws LogicException for a card with variants
     */
    public function setStock(Stockable $stockable, ?int $qty, ?StockContext $context = null): void
    {
        if ($qty !== null) {
            $qty = max($qty, 0);
        }

        $model = $this->model($stockable);
        $productId = $stockable->stockProductId();

        DB::transaction(function () use ($model, $stockable, $productId, $qty, $context): void {
            $products = $this->lockProducts([$productId]);
            $variants = $stockable->stockVariantId() === null ? new Collection : $this->lockVariants([(int) $stockable->stockVariantId()]);

            $locked = $stockable->stockVariantId() === null ? $products->get($productId) : $variants->get((int) $stockable->stockVariantId());

            if ($stockable->stockVariantId() === null && $locked instanceof Product && $locked->has_variants) {
                throw new LogicException('The stock of a card with variants is an aggregate of its variants.');
            }

            if ($locked instanceof Product && $locked->isBundle()) {
                throw new LogicException('A bundle has no stock of its own.');
            }

            if ($locked !== null && $locked->stock_qty !== $qty) {
                $watch = $this->journal->watch([$locked]);
                $locked->stock_qty = $qty;
                $locked->saveQuietly();
                $this->journal->record($watch, ($context ?? new StockContext)->withDefaults(StockMovementReason::Manual));
                $this->touchBundles([$productId]);
            }

            if ($stockable->stockVariantId() !== null) {
                $this->aggregator->rollupStock($productId);
            }

            $model->stock_qty = $qty;
            $model->syncOriginalAttribute('stock_qty');

            $this->forgetHomePage();
        });
    }

    /**
     * A card whose variants are being switched off starts over as an ordinary product: nothing is held any more (VR-25
     * has checked that no unfinished request holds its stock), the aggregate stock stays as the product's own. The
     * journal row (SJ-06) goes from the last figure recorded for the card to the aggregate, so its chain holds; call
     * this before the variants are deleted.
     */
    public function clearReservedOfCard(Product $product, ?StockContext $context = null): void
    {
        DB::transaction(function () use ($product, $context): void {
            $locked = $this->lockProducts([$product->id])->get($product->id);

            if ($locked !== null) {
                $last = StockMovement::query()
                    ->where('product_id', $locked->id)->where('is_variant_row', false)
                    ->orderByDesc('id')->first();
                $watch = new StockWatch([[
                    'unit' => $locked,
                    'stock' => $last !== null ? $last->stock_after : $locked->stock_qty,
                    'reserved' => $last !== null ? $last->reserved_after : (int) $locked->reserved_qty,
                ]]);

                if ($locked->reserved_qty !== 0) {
                    $locked->reserved_qty = 0;
                    $locked->saveQuietly();
                }

                $this->journal->record($watch, ($context ?? new StockContext)->withDefaults(StockMovementReason::VariantsChanged));
            }

            $product->reserved_qty = 0;
            $product->syncOriginalAttribute('reserved_qty');

            $this->forgetHomePage();
        });
    }

    /**
     * Variants were just switched on (VR-25, SJ-06): the card's own figures became the aggregate. `$stockBefore` and
     * `$reservedBefore` are the card's figures read under its lock before the switch.
     */
    public function recordVariantsEnabled(Product $product, ?int $stockBefore, int $reservedBefore, ?StockContext $context = null): void
    {
        DB::transaction(function () use ($product, $stockBefore, $reservedBefore, $context): void {
            $locked = $this->lockProducts([$product->id])->get($product->id);

            if ($locked !== null) {
                $this->journal->record(
                    new StockWatch([['unit' => $locked, 'stock' => $stockBefore, 'reserved' => $reservedBefore]]),
                    ($context ?? new StockContext)->withDefaults(StockMovementReason::VariantsChanged),
                );
            }
        });
    }

    /**
     * Order created: stock_qty -= qty. Without «под заказ» a shortage throws; with it only the available part is
     * deducted (the rest is back-ordered).
     *
     * @throws InsufficientStockException
     */
    public function deductForOrder(Order $order, ?StockContext $context = null): void
    {
        if (! $this->settings->stock_tracking) {
            return;
        }

        $this->run($order, false, StockMovementReason::OrderCreated, $context, function (Order $fresh, Collection $rows, Closure $unit): void {
            foreach ($rows as $row) {
                $stockable = $unit($row);

                if ($stockable === null || $stockable->stock_qty === null) {
                    continue;
                }

                $available = max($stockable->stock_qty - $stockable->reserved_qty, 0);

                if ($row->stockRowQty() > $available && ! $this->settings->allow_backorder) {
                    throw new InsufficientStockException($stockable, $available);
                }

                $applied = $this->settings->allow_backorder ? min($row->stockRowQty(), $available) : $row->stockRowQty();

                $stockable->stock_qty -= $applied;
                $stockable->saveQuietly();
                $row->markStockApplied($applied);
            }

            $this->markOrder($fresh, true);
        });
    }

    /**
     * Order cancelled: stock_qty += exactly what was deducted.
     */
    public function returnForOrder(Order $order, ?StockContext $context = null): void
    {
        $this->run($order, true, StockMovementReason::OrderCancelled, $context, function (Order $fresh, Collection $rows, Closure $unit): void {
            foreach ($rows as $row) {
                $stockable = $unit($row);

                if ($stockable !== null && $stockable->stock_qty !== null && $row->stockRowApplied() > 0) {
                    $stockable->stock_qty += $row->stockRowApplied();
                    $stockable->saveQuietly();
                }

                $row->markStockApplied(0);
            }

            $this->markOrder($fresh, false);
        });
    }

    /**
     * Reservation created: reserved_qty += qty; the available stock must cover it.
     *
     * @throws InsufficientStockException
     */
    public function holdForReservation(Order $order, ?StockContext $context = null): void
    {
        if (! $this->settings->stock_tracking) {
            return;
        }

        $this->run($order, false, StockMovementReason::ReservationHeld, $context, function (Order $fresh, Collection $rows, Closure $unit): void {
            foreach ($rows as $row) {
                $stockable = $unit($row);

                if ($stockable === null || $stockable->stock_qty === null) {
                    continue;
                }

                $available = max($stockable->stock_qty - $stockable->reserved_qty, 0);

                if ($row->stockRowQty() > $available) {
                    throw new InsufficientStockException($stockable, $available);
                }

                $stockable->reserved_qty += $row->stockRowQty();
                $stockable->saveQuietly();
                $row->markStockApplied($row->stockRowQty());
            }

            $this->markOrder($fresh, true);
        });
    }

    /**
     * Reservation cancelled or expired: reserved_qty -= held quantity. The method cannot tell the two apart: the
     * caller names `reservation_expired` in the context.
     */
    public function releaseReservation(Order $order, ?StockContext $context = null): void
    {
        $this->run($order, true, StockMovementReason::ReservationReleased, $context, function (Order $fresh, Collection $rows, Closure $unit): void {
            foreach ($rows as $row) {
                $stockable = $unit($row);

                if ($stockable !== null && $row->stockRowApplied() > 0) {
                    $stockable->reserved_qty = max($stockable->reserved_qty - $row->stockRowApplied(), 0);
                    $stockable->saveQuietly();
                }

                $row->markStockApplied(0);
            }

            $this->markOrder($fresh, false);
        });
    }

    /**
     * Reservation picked up: reserved_qty -= held, stock_qty -= held.
     */
    public function completeReservation(Order $order, ?StockContext $context = null): void
    {
        $this->run($order, true, StockMovementReason::ReservationCompleted, $context, function (Order $fresh, Collection $rows, Closure $unit): void {
            foreach ($rows as $row) {
                $stockable = $unit($row);

                if ($stockable !== null && $row->stockRowApplied() > 0) {
                    $stockable->reserved_qty = max($stockable->reserved_qty - $row->stockRowApplied(), 0);

                    if ($stockable->stock_qty !== null) {
                        $stockable->stock_qty = max($stockable->stock_qty - $row->stockRowApplied(), 0);
                    }

                    $stockable->saveQuietly();
                }

                $row->markStockApplied(0);
            }

            $this->markOrder($fresh, false);
        });
    }

    /**
     * Request is being deleted: an active (non-final) request that still holds stock gives it back, so a deleted
     * reservation / order never keeps `reserved_qty` / `stock_qty` occupied. A request in a final status already
     * settled its stock (a completed order keeps its deduction). Idempotent.
     */
    public function settleForDeletion(Order $order, ?StockContext $context = null): void
    {
        $context = ($context ?? new StockContext)->withReason(StockMovementReason::OrderDeleted);

        DB::transaction(function () use ($order, $context): void {
            /** @var Order|null $fresh */
            $fresh = Order::withTrashed()->whereKey($order->getKey())->lockForUpdate()->first();

            if ($fresh === null || ! $fresh->stock_applied || $fresh->status->isFinal()) {
                return;
            }

            match ($fresh->type) {
                OrderType::Reservation => $this->releaseReservation($fresh, $context),
                OrderType::Order => $this->returnForOrder($fresh, $context),
                default => null,
            };

            $order->stock_applied = $fresh->stock_applied;
            $order->syncOriginalAttribute('stock_applied');
        });
    }

    /**
     * Common frame: transaction, order lock, idempotency check, then products and variants locked in id order and the
     * card aggregates rolled up. `$work` receives the order, its accounting rows and a resolver
     * `fn (StockRow): Product|ProductVariant|null` that returns the locked stockable of a row (null: nothing to do).
     *
     * The rows are the ordinary positions and, for bundle lines, the components of their snapshot (BN-35): the line of
     * a bundle itself takes no part, only the number of complete bundles it stands for is kept on it.
     *
     * @param  bool  $requiresApplied  true: only act on an order whose stock was applied; false: only on one whose was not
     * @param  callable(Order, Collection<int, StockRow>, Closure(StockRow): (Product|ProductVariant|null)): void  $work
     */
    private function run(Order $order, bool $requiresApplied, StockMovementReason $reason, ?StockContext $context, callable $work): void
    {
        DB::transaction(function () use ($order, $requiresApplied, $reason, $context, $work): void {
            /** @var Order|null $fresh */
            $fresh = Order::withTrashed()->whereKey($order->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return;
            }

            if ($fresh->stock_applied !== $requiresApplied) {
                // Nothing to do (already applied / already settled); show the caller the real flag.
                $order->stock_applied = $fresh->stock_applied;
                $order->syncOriginalAttribute('stock_applied');

                return;
            }

            $items = $fresh->items()->get();
            $bundles = $items->filter(fn (OrderItem $item): bool => $item->is_bundle);

            // One more query only when the request has a bundle line.
            if ($bundles->isNotEmpty()) {
                $bundles->load('components');
            }

            /** @var Collection<int, StockRow> $rows */
            $rows = new Collection;

            foreach ($items as $item) {
                if (! $item->is_bundle) {
                    $rows->push($item);

                    continue;
                }

                foreach ($item->components as $component) {
                    $rows->push($component);
                }
            }

            $rows = $rows->filter(fn (StockRow $row): bool => $row->stockRowProductId() !== null)->values();
            $productIds = $rows->map(fn (StockRow $row): int => (int) $row->stockRowProductId())->all();

            // 19.5: products first (also the cards of variants), then variants, each ascending by id.
            $products = $this->lockProducts($productIds);
            $variants = $this->lockVariants($rows->map(fn (StockRow $row): ?int => $row->stockRowVariantId())->filter()->values()->all());

            // The cards are locked already: hand them to the variants, so messages need no extra query.
            foreach ($variants as $variant) {
                $card = $products->get($variant->product_id);

                if ($card !== null) {
                    $variant->setRelation('product', $card);
                }
            }

            $unit = function (StockRow $row) use ($products, $variants): Product|ProductVariant|null {
                if ($row->stockRowVariantId() !== null) {
                    return $variants->get((int) $row->stockRowVariantId());
                }

                $product = $products->get((int) $row->stockRowProductId());

                // A card with variants and a bundle have no stock of their own: such a row changes nothing.
                return $product !== null && ! $product->has_variants && ! $product->isBundle() ? $product : null;
            };

            $watch = $this->journal->watch([...$products->values()->all(), ...$variants->values()->all()]);
            $applied = $rows->map(fn (StockRow $row): int => $row->stockRowApplied())->all();

            $work($fresh, $rows, $unit);
            $this->saveComponents($rows);

            $labels = [];

            foreach ($rows as $row) {
                if ($row->stockRowVariantId() !== null && $row->stockRowVariantLabel() !== null) {
                    $labels[$row->stockRowVariantId()] = $row->stockRowVariantLabel();
                }
            }

            $this->journal->record($watch, ($context ?? new StockContext)
                ->withDefaults($reason, StockDocumentType::Order, $fresh->id, $fresh->number)
                ->withVariantLabels($labels), bundles: $this->bundleMovements($bundles, $rows, $applied));

            foreach ($rows->filter(fn (StockRow $row): bool => $row->stockRowVariantId() !== null)->map(fn (StockRow $row): int => (int) $row->stockRowProductId())->unique() as $productId) {
                $this->aggregator->rollupStock((int) $productId);
            }

            foreach ($bundles as $item) {
                $this->countBundles($item);
            }

            $this->touchBundles($productIds);
            $this->forgetHomePage();

            // Keep the caller's instances in sync.
            $order->stock_applied = $fresh->stock_applied;

            if ($order->relationLoaded('items')) {
                foreach ($order->items as $loaded) {
                    $match = $items->firstWhere('id', $loaded->id);

                    if ($match !== null) {
                        $loaded->stock_applied_qty = $match->stock_applied_qty;
                        $loaded->syncOriginalAttribute('stock_applied_qty');

                        if ($match->is_bundle) {
                            $loaded->setRelation('components', $match->components);
                        }
                    }
                }
            }

            $order->syncOriginalAttribute('stock_applied');
        });
    }

    /**
     * The changed component rows of an operation, one UPDATE per distinct applied quantity (NF-141).
     *
     * @param  Collection<int, StockRow>  $rows
     */
    private function saveComponents(Collection $rows): void
    {
        /** @var array<int, list<int>> $byQty */
        $byQty = [];

        foreach ($rows as $row) {
            if ($row instanceof OrderItemComponent && $row->isDirty('stock_applied_qty')) {
                $byQty[$row->stock_applied_qty][] = $row->id;
                $row->syncOriginalAttribute('stock_applied_qty');
            }
        }

        foreach ($byQty as $qty => $ids) {
            OrderItemComponent::query()->whereKey($ids)->update(['stock_applied_qty' => $qty]);
        }
    }

    /**
     * BN-32: the applied quantity of a bundle line is the number of complete bundles among its components.
     */
    private function countBundles(OrderItem $item): void
    {
        $count = $item->components->map(fn (OrderItemComponent $component): int => intdiv($component->stock_applied_qty, max($component->unit_qty, 1)))->min();
        $count = (int) ($count ?? 0);

        if ($item->stock_applied_qty !== $count) {
            $item->stock_applied_qty = $count;
            $item->save();
        }
    }

    /**
     * BN-36: per unit of stock, how much of the operation went in bundles (the change of the applied quantity of the
     * component rows) and the articles of those bundles, taken from the lines at hand.
     *
     * @param  EloquentCollection<int, OrderItem>  $bundles
     * @param  Collection<int, StockRow>  $rows
     * @param  array<int, int>  $before  applied quantity of each row before the operation
     * @return array<string, array{qty: int, skus: list<string>}>
     */
    private function bundleMovements(EloquentCollection $bundles, Collection $rows, array $before): array
    {
        if ($bundles->isEmpty()) {
            return [];
        }

        $skus = $bundles->pluck('sku', 'id');
        $movements = [];

        foreach ($rows as $index => $row) {
            if (! $row instanceof OrderItemComponent) {
                continue;
            }

            $moved = abs($row->stockRowApplied() - $before[$index]);

            if ($moved === 0) {
                continue;
            }

            $key = $row->variant_id !== null ? 'v:'.$row->variant_id : 'p:'.$row->product_id;
            $movements[$key]['qty'] = ($movements[$key]['qty'] ?? 0) + $moved;
            $movements[$key]['skus'][(string) $skus->get($row->order_item_id)] = true;
        }

        return array_map(fn (array $movement): array => ['qty' => $movement['qty'], 'skus' => array_map(strval(...), array_keys($movement['skus']))], $movements);
    }

    /**
     * BN-36: the quantities moved in bundles, per unit of stock, with the articles of the bundles.
     *
     * @param  list<array{int, int|null, int, string}>  $moved  product id, variant id, quantity, article of the bundle
     * @return array<string, array{qty: int, skus: list<string>}>
     */
    private function unitMovements(array $moved): array
    {
        $movements = [];

        foreach ($moved as [$productId, $variantId, $qty, $sku]) {
            if ($qty === 0) {
                continue;
            }

            $key = $variantId !== null ? 'v:'.$variantId : 'p:'.$productId;
            $movements[$key]['qty'] = ($movements[$key]['qty'] ?? 0) + $qty;
            $movements[$key]['skus'][$sku] = true;
        }

        return array_map(fn (array $movement): array => ['qty' => $movement['qty'], 'skus' => array_map(strval(...), array_keys($movement['skus']))], $movements);
    }

    /**
     * Stock part of an order edit (OE-04, 24.5): the only write of stock when the items of an order are edited. Locks
     * the order, the products and the variants (ascending ids) and counts the change per line from its old quantity:
     * no change in quantity touches nothing; an increase deducts (order) / holds (reservation) what is available - all of
     * it, or without «под заказ» a shortage rejects the whole edit; a decrease first drops the part of the line that was
     * never applied and returns / releases only the rest; a removed line (`newQty` 0) returns what it had applied. A
     * request whose `stock_applied` flag is off, and a unit with `stock_qty IS NULL`, are not counted at all.
     *
     * Returns one effect per change, in the order of `$changes`; the caller stores `appliedQty` on the lines.
     *
     * @param  list<StockChange>  $changes
     * @param  StockContext|null  $context  a new order passes `order_created` here (the default is `order_edited`)
     * @param  (Closure(list<StockEffect>): void)|null  $beforeJournal  runs after the stock is saved and before the
     *                                                                  journal row is written (a new order takes its
     *                                                                  number here, after the products are locked)
     * @return list<StockEffect>
     *
     * @throws EditStockShortageException
     */
    public function applyItemChanges(Order $order, array $changes, ?StockContext $context = null, ?Closure $beforeJournal = null): array
    {
        return DB::transaction(function () use ($order, $changes, $context, $beforeJournal): array {
            /** @var Order $fresh */
            $fresh = Order::withTrashed()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // 19.5: products first (also the cards of variants), then variants, each ascending by id.
            $products = $this->lockProducts(array_map(fn (StockChange $change): int => $change->productId, $changes));
            $variants = $this->lockVariants(array_values(array_filter(array_map(fn (StockChange $change): ?int => $change->variantId, $changes))));
            $watch = $this->journal->watch([...$products->values()->all(), ...$variants->values()->all()]);
            $effects = $this->planItemChanges($fresh, $changes, $products, $variants);

            $shortages = [];

            foreach ($effects as $effect) {
                if ($effect->shortage !== null) {
                    $shortages[$effect->name] = $effect->shortage;
                }
            }

            if ($shortages !== []) {
                throw new EditStockShortageException($shortages);
            }

            foreach ([...$products->all(), ...$variants->all()] as $model) {
                if ($model->isDirty()) {
                    $model->saveQuietly();
                }
            }

            foreach (collect($changes)->filter(fn (StockChange $change): bool => $change->variantId !== null)->pluck('productId')->unique() as $productId) {
                $this->aggregator->rollupStock((int) $productId);
            }

            // BN-35: the applied quantity of the component rows of bundle lines, saved together.
            $components = new Collection;
            $moved = [];

            foreach ($changes as $index => $change) {
                if ($change->component !== null) {
                    $change->component->markStockApplied($effects[$index]->appliedQty);
                    $components->push($change->component);
                }

                if ($change->bundleSku !== null && $effects[$index]->tracked) {
                    $moved[] = [$change->productId, $change->variantId, abs($effects[$index]->appliedQty - $change->appliedQty), $change->bundleSku];
                }
            }

            $this->saveComponents($components);

            if ($beforeJournal !== null) {
                $beforeJournal($effects);
            }

            $this->journal->record($watch, ($context ?? new StockContext)
                ->withDefaults(StockMovementReason::OrderEdited, StockDocumentType::Order, $fresh->id, $order->number ?? $fresh->number), bundles: $this->unitMovements($moved));

            $this->touchBundles(array_map(fn (StockChange $change): int => $change->productId, $changes));
            $this->forgetHomePage();

            return $effects;
        });
    }

    /**
     * SJ-11: a manual correction of one unit, `adjustment`. `$relative`: `$value` is added to the stock read under lock
     * (not to the figure the staff member saw); otherwise `$value` is the new stock. Returns the new stock.
     *
     * @throws StockOperationException the unit is not tracked, the result would be negative, or it is a card with variants
     */
    public function adjust(Stockable $stockable, int $value, bool $relative = true, ?StockContext $context = null): int
    {
        $model = $this->model($stockable);
        $productId = $stockable->stockProductId();
        $variantId = $stockable->stockVariantId();

        return DB::transaction(function () use ($model, $productId, $variantId, $value, $relative, $context): int {
            $products = $this->lockProducts([$productId]);
            $variants = $variantId === null ? new Collection : $this->lockVariants([(int) $variantId]);
            $locked = $variantId === null ? $products->get($productId) : $variants->get((int) $variantId);

            if ($variantId === null && $locked instanceof Product && $locked->has_variants) {
                throw StockOperationException::card();
            }

            if ($locked instanceof Product && $locked->isBundle()) {
                throw StockOperationException::bundle();
            }

            if ($locked === null || $locked->stock_qty === null) {
                throw StockOperationException::untracked($model->stockName());
            }

            $new = $relative ? $locked->stock_qty + $value : $value;

            if ($new < 0) {
                throw StockOperationException::negative($model->stockName(), $locked->stock_qty);
            }

            $watch = $this->journal->watch([$locked]);
            $locked->stock_qty = $new;

            if ($locked->isDirty()) {
                $locked->saveQuietly();
            }

            if ($variantId !== null) {
                $this->aggregator->rollupStock($productId);
            }

            $this->journal->record($watch, ($context ?? new StockContext)->withDefaults(StockMovementReason::Adjustment));
            $this->touchBundles([$productId]);
            $this->forgetHomePage();

            $model->stock_qty = $new;
            $model->syncOriginalAttribute('stock_qty');

            return $new;
        });
    }

    /**
     * Goods arrive (RC-06, RT-08): stock_qty += qty, `receiving` unless the context says otherwise. A unit without
     * stock tracking is left alone, unless `$startTracking` (its tracking starts with the received quantity). A deleted
     * unit, a card with variants and a missing unit get nothing. One result per line, in order.
     *
     * @param  list<StockQuantity>  $lines
     * @return list<StockApplied>
     */
    public function receive(array $lines, ?StockContext $context = null, bool $startTracking = false): array
    {
        $this->assertNotNegative($lines);

        return $this->document($lines, StockMovementReason::Receiving, $context, function (array $units) use ($lines, $startTracking): array {
            $results = [];

            foreach ($lines as $index => $line) {
                $unit = $units[$index];
                $before = $unit?->stock_qty;
                $applied = 0;

                if ($unit !== null && ! $this->isDeleted($unit) && ($before !== null || $startTracking) && $line->qty > 0) {
                    $unit->stock_qty = (int) $before + $line->qty;
                    $applied = $line->qty;
                }

                $results[] = new StockApplied($line->productId, $line->variantId, $applied, $before, $unit?->stock_qty, (int) $unit?->reserved_qty);
            }

            return $results;
        }, $startTracking);
    }

    /**
     * A receipt or a return is cancelled (RC-08, RT-09): stock_qty -= qty, `receiving_cancelled` unless the context
     * says otherwise. All or nothing: a unit whose available stock is smaller than the quantity refuses the whole
     * operation. A unit without stock tracking and a unit that is gone are skipped.
     *
     * @param  list<StockQuantity>  $lines
     * @return list<StockApplied>
     *
     * @throws StockOperationException with the names and the available quantities of the short units
     */
    public function withdraw(array $lines, ?StockContext $context = null): array
    {
        $this->assertNotNegative($lines);

        return $this->document($lines, StockMovementReason::ReceivingCancelled, $context, function (array $units) use ($lines): array {
            $wanted = [];

            foreach ($lines as $index => $line) {
                if ($units[$index] !== null) {
                    $key = $line->productId.':'.($line->variantId ?? 0);
                    $wanted[$key] = [$units[$index], ($wanted[$key][1] ?? 0) + $line->qty];
                }
            }

            $shortages = [];

            foreach ($wanted as [$unit, $qty]) {
                if ($unit->stock_qty !== null && $unit->stock_qty - $unit->reserved_qty < $qty) {
                    $shortages[$unit->stockName()] = max($unit->stock_qty - $unit->reserved_qty, 0);
                }
            }

            if ($shortages !== []) {
                throw StockOperationException::shortage($shortages);
            }

            $results = [];

            foreach ($lines as $index => $line) {
                $unit = $units[$index];
                $before = $unit?->stock_qty;
                $applied = 0;

                if ($unit !== null && $before !== null) {
                    $unit->stock_qty = $before - $line->qty;
                    $applied = $line->qty;
                }

                $results[] = new StockApplied($line->productId, $line->variantId, $applied, $before, $unit?->stock_qty, (int) $unit?->reserved_qty);
            }

            return $results;
        });
    }

    /**
     * A stocktake is posted (IV-09): stock_qty = max(stock_qty + delta, 0), `stocktaking`. Reservations are not
     * touched. `applied` of a result is the difference really applied; an untracked, deleted or missing unit gets 0.
     *
     * @param  list<StockDelta>  $lines
     * @return list<StockApplied>
     */
    public function applyDeltas(array $lines, ?StockContext $context = null): array
    {
        return $this->document($lines, StockMovementReason::Stocktaking, $context, function (array $units) use ($lines): array {
            $results = [];

            foreach ($lines as $index => $line) {
                $unit = $units[$index];
                $before = $unit?->stock_qty;
                $applied = 0;

                if ($unit !== null && ! $this->isDeleted($unit) && $before !== null) {
                    $unit->stock_qty = max($before + $line->delta, 0);
                    $applied = $unit->stock_qty - $before;
                }

                $results[] = new StockApplied($line->productId, $line->variantId, $applied, $before, $unit?->stock_qty, (int) $unit?->reserved_qty);
            }

            return $results;
        });
    }

    /**
     * Frame of the document operations: transaction, products then variants locked in id order (19.5; the document row,
     * if any, was locked by the caller first), the work on the locked units, one save per changed unit, the card
     * aggregates and one journal INSERT.
     *
     * @param  list<StockQuantity|StockDelta>  $lines
     * @param  Closure(list<Product|ProductVariant|null>): list<StockApplied>  $work  gets the unit of every line
     * @return list<StockApplied>
     */
    private function document(array $lines, StockMovementReason $reason, ?StockContext $context, Closure $work, bool $countStartedTracking = false): array
    {
        return DB::transaction(function () use ($lines, $reason, $context, $work, $countStartedTracking): array {
            $products = $this->lockProducts(array_map(fn (StockQuantity|StockDelta $line): int => $line->productId, $lines));
            $variants = $this->lockVariants(array_values(array_filter(array_map(fn (StockQuantity|StockDelta $line): ?int => $line->variantId, $lines))));

            foreach ($variants as $variant) {
                $card = $products->get($variant->product_id);

                if ($card !== null) {
                    $variant->setRelation('product', $card);
                }
            }

            $units = array_map(function (StockQuantity|StockDelta $line) use ($products, $variants): Product|ProductVariant|null {
                if ($line->variantId !== null) {
                    $variant = $variants->get($line->variantId);

                    return $variant !== null && $variant->product_id === $line->productId ? $variant : null;
                }

                $product = $products->get($line->productId);

                return $product !== null && ! $product->has_variants && ! $product->isBundle() ? $product : null;
            }, $lines);

            $watch = $this->journal->watch([...$products->values()->all(), ...$variants->values()->all()]);
            $results = $work($units);
            $cards = [];

            foreach ([...$products->values()->all(), ...$variants->values()->all()] as $model) {
                if ($model->isDirty()) {
                    $model->saveQuietly();

                    if ($model instanceof ProductVariant) {
                        $cards[$model->product_id] = true;
                    }
                }
            }

            foreach (array_keys($cards) as $productId) {
                $this->aggregator->rollupStock($productId);
            }

            // BN-36, BN-44: the lines of a document that returned from or go back to a bundle.
            $moved = [];

            foreach ($lines as $index => $line) {
                if ($line instanceof StockQuantity && $line->bundleSku !== null) {
                    $moved[] = [$line->productId, $line->variantId, abs($results[$index]->applied), $line->bundleSku];
                }
            }

            $this->journal->record($watch, ($context ?? new StockContext)->withDefaults($reason), $countStartedTracking, $this->unitMovements($moved));
            $this->touchBundles(array_map(fn (StockQuantity|StockDelta $line): int => $line->productId, $lines));
            $this->forgetHomePage();

            return $results;
        });
    }

    private function isDeleted(Product|ProductVariant $unit): bool
    {
        return $unit->trashed() || ($unit instanceof ProductVariant && $unit->stockProduct()->trashed());
    }

    /**
     * @param  list<StockQuantity>  $lines
     */
    private function assertNotNegative(array $lines): void
    {
        foreach ($lines as $line) {
            if ($line->qty < 0) {
                throw new InvalidArgumentException('A quantity cannot be negative.');
            }
        }
    }

    /**
     * The same plan as {@see applyItemChanges()} without locks and without writing anything (the preview of the editor,
     * OE-10). A shortage is reported in the effect instead of thrown.
     *
     * @param  list<StockChange>  $changes
     * @return list<StockEffect>
     */
    public function previewItemChanges(Order $order, array $changes): array
    {
        $fresh = Order::withTrashed()->whereKey($order->getKey())->first() ?? $order;
        $products = Product::withTrashed()->whereIn('id', array_values(array_unique(array_map(fn (StockChange $change): int => $change->productId, $changes))))->get()->keyBy('id');
        $variantIds = array_values(array_unique(array_filter(array_map(fn (StockChange $change): ?int => $change->variantId, $changes))));
        $variants = $variantIds === [] ? new Collection : ProductVariant::withTrashed()->whereIn('id', $variantIds)->get()->keyBy('id');

        return $this->planItemChanges($fresh, $changes, $products, $variants);
    }

    /**
     * Counts the effects and applies them to the given models in memory (the caller saves them or throws them away).
     *
     * @param  list<StockChange>  $changes
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, ProductVariant>  $variants
     * @return list<StockEffect>
     */
    private function planItemChanges(Order $order, array $changes, Collection $products, Collection $variants): array
    {
        foreach ($variants as $variant) {
            $card = $products->get($variant->product_id);

            if ($card !== null) {
                $variant->setRelation('product', $card);
            }
        }

        $reservation = $order->type === OrderType::Reservation;
        $backorder = ! $reservation && $this->settings->allow_backorder;
        $effects = [];

        foreach ($changes as $change) {
            // The unit: a variant, or a product without variants (a card with variants has no stock of its own).
            if ($change->variantId !== null) {
                $unit = $variants->get($change->variantId);
            } else {
                $card = $products->get($change->productId);
                $unit = $card !== null && ! $card->has_variants && ! $card->isBundle() ? $card : null;
            }

            $name = $unit?->stockName() ?? (string) ($products->get($change->productId)->name ?? '');
            $applied = min($change->appliedQty, $change->newQty);

            // A reservation line whose unit lost its stock figure after the hold (stock_qty NULL now) still gives back
            // what it holds when it shrinks or goes away, like releaseReservation() does (D-051 spirit).
            if ($reservation && $order->stock_applied && $unit !== null && $unit->stock_qty === null
                && $change->newQty < $change->oldQty && $change->appliedQty > 0) {
                $give = $change->oldQty - $change->newQty;
                $toReturn = $give - min($give, $change->oldQty - $change->appliedQty);
                $applied = min($change->appliedQty - $toReturn, $change->newQty);
                $release = min($change->appliedQty - $applied, $unit->reserved_qty);
                $unit->reserved_qty -= $release;
                $effects[] = new StockEffect($change->key, $name, $applied, reservedDelta: -$release, tracked: true);

                continue;
            }

            if (! $order->stock_applied || $unit === null || $unit->stock_qty === null) {
                $effects[] = new StockEffect($change->key, $name, $applied);

                continue;
            }

            if ($change->newQty === $change->oldQty) {
                $effects[] = new StockEffect($change->key, $name, $applied, tracked: true);

                continue;
            }

            $delta = 0;

            if ($change->newQty > $change->oldQty) {
                $take = $change->newQty - $change->oldQty;
                $available = max($unit->stock_qty - $unit->reserved_qty, 0);

                if ($take > $available && ! $backorder) {
                    $effects[] = new StockEffect($change->key, $name, $applied, shortage: $available, tracked: true);

                    continue;
                }

                $taken = $backorder ? min($take, $available) : $take;
                $delta = $taken;
                $applied = min($change->appliedQty + $taken, $change->newQty);
            } else {
                $give = $change->oldQty - $change->newQty;
                $fromUnapplied = min($give, $change->oldQty - $change->appliedQty);
                $toReturn = $give - $fromUnapplied;
                $delta = -$toReturn;
                $applied = min($change->appliedQty - $toReturn, $change->newQty);
            }

            if ($reservation) {
                $unit->reserved_qty = max($unit->reserved_qty + $delta, 0);
                $effects[] = new StockEffect($change->key, $name, $applied, reservedDelta: $delta, tracked: true);
            } else {
                $unit->stock_qty = max($unit->stock_qty - $delta, 0);
                $effects[] = new StockEffect($change->key, $name, $applied, stockDelta: -$delta, tracked: true);
            }
        }

        return $effects;
    }

    /**
     * The model that carries the figures of a stockable: a product or a variant.
     */
    private function model(Stockable $stockable): Product|ProductVariant
    {
        if ($stockable instanceof Product || $stockable instanceof ProductVariant) {
            return $stockable;
        }

        throw new LogicException('A stockable is a product or a variant.');
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Product>
     */
    private function lockProducts(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return Product::withTrashed()
            ->whereIn('id', array_values(array_unique($ids)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ProductVariant>
     */
    private function lockVariants(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return ProductVariant::withTrashed()
            ->whereIn('id', array_values(array_unique($ids)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Stock is written with `saveQuietly()` (no model events), but the cached home page shows availability:
     * drop it once the transaction commits.
     */
    private function forgetHomePage(): void
    {
        DB::afterCommit(static fn () => HomePageRenderer::forget());
    }

    /**
     * BN-13: the caches of the bundles with these products follow after the commit; no work while no bundle exists.
     *
     * @param  list<int>  $productIds
     */
    private function touchBundles(array $productIds): void
    {
        app(BundleAggregator::class)->touch($productIds);
    }

    private function markOrder(Order $order, bool $applied): void
    {
        $order->stock_applied = $applied;
        $order->save();
    }
}
