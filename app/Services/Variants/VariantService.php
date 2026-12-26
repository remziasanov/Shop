<?php

declare(strict_types=1);

namespace App\Services\Variants;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StockMovementReason;
use App\Exceptions\VariantException;
use App\Models\CartItem;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantValue;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleGuard;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use App\Settings\CatalogSettings;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Variants of a product card (VR-02…VR-05, VR-24, VR-25, VR-27): axes, enabling and disabling, CRUD, bulk operations.
 *
 * Every write runs in a transaction that locks the card row first (the lock order of 19.5: card, then its variants) and
 * validates the SKU through {@see SkuGuard}. Stock goes through {@see StockService}; the prices of a variant and the
 * aggregates of the card follow from the model observers. Failures throw {@see VariantException} (or a
 * ValidationException with the key `sku`).
 *
 * Variant data (`create()` / `update()`): `values` (list of option value ids, one per axis), `sku`, `barcode`,
 * `base_price`, `cost_price`, `compare_at_price`, `fixed_price` (rubles string or null = inherit the card),
 * `stock_qty` (int, null = not tracked), `low_stock_threshold` (int, null = inherit), `is_active`, `sort_order`. Absent keys are left as they are on update.
 */
final class VariantService
{
    public const MAX_AXES = 3;

    /** Bulk operations work in batches of this many variants (19.7). */
    public const CHUNK_SIZE = 100;

    /** Price columns a variant may override. */
    public const PRICE_FIELDS = ['base_price', 'cost_price', 'compare_at_price', 'fixed_price'];

    public function __construct(
        private readonly SkuGuard $skus,
        private readonly VariantAggregator $aggregator,
        private readonly CatalogSettings $settings,
        private readonly StockService $stock,
    ) {}

    /**
     * Limit of variants per card (VR-02).
     */
    public function maxVariants(): int
    {
        return max(1, $this->settings->max_variants_per_product);
    }

    /**
     * Combination hash (VR-04): sha1 of the sorted option value ids joined by commas.
     *
     * @param  list<int>  $valueIds
     */
    public static function comboHash(array $valueIds): string
    {
        $ids = array_map('intval', $valueIds);
        sort($ids);

        return sha1(implode(',', $ids));
    }

    /**
     * Axes of the card in order.
     *
     * @return Collection<int, OptionType>
     */
    public function axes(Product $product): Collection
    {
        return $product->options()->get();
    }

    /**
     * Sets the axes: 1 to 3 option types, in the given order (VR-02). The set cannot change while the card has
     * variants (their values depend on it); only the order can.
     *
     * @param  list<int>  $optionTypeIds
     *
     * @throws VariantException
     */
    public function setAxes(Product $product, array $optionTypeIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $optionTypeIds)));

        if (count($ids) < 1 || count($ids) > self::MAX_AXES) {
            throw VariantException::axesCount();
        }

        if (OptionType::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw VariantException::axesUnknown();
        }

        DB::transaction(function () use ($product, $ids): void {
            $this->lockCard($product);

            $current = DB::table('product_options')->where('product_id', $product->id)->pluck('option_type_id')->map(fn (mixed $id): int => (int) $id)->all();
            $sameSet = count($current) === count($ids) && array_diff($current, $ids) === [];

            if (! $sameSet && ProductVariant::query()->where('product_id', $product->id)->exists()) {
                throw VariantException::axesLocked();
            }

            DB::table('product_options')->where('product_id', $product->id)->whereNotIn('option_type_id', $ids)->delete();

            foreach ($ids as $position => $typeId) {
                if (in_array($typeId, $current, true)) {
                    DB::table('product_options')->where('product_id', $product->id)->where('option_type_id', $typeId)->update(['sort_order' => $position]);
                } else {
                    DB::table('product_options')->insert(['product_id' => $product->id, 'option_type_id' => $typeId, 'sort_order' => $position]);
                }
            }

            $product->unsetRelation('options');
        });
    }

    /**
     * Switches variants on for a card (VR-02, VR-25) and sets its axes. Refused while unfinished requests contain the
     * product. With `$currentDataValueIds` (one option value per axis) the card's current prices and stock move into
     * the first variant («Создать модификацию из текущих данных»).
     *
     * @param  list<int>  $axisOptionTypeIds
     * @param  list<int>|null  $currentDataValueIds
     * @return ProductVariant|null the created first variant
     *
     * @throws VariantException
     */
    public function enable(Product $product, array $axisOptionTypeIds, ?array $currentDataValueIds = null): ?ProductVariant
    {
        return DB::transaction(function () use ($product, $axisOptionTypeIds, $currentDataValueIds): ?ProductVariant {
            $locked = $this->lockCard($product);

            $switching = ! $locked->has_variants;

            if ($switching) {
                $this->assertNoUnfinishedRequests($locked);
                $this->assertNotInBundles($locked);
            }

            // SJ-06: the card's own figures before they become the aggregate of the variants.
            $ownStock = $locked->stock_qty;
            $ownReserved = (int) $locked->reserved_qty;

            $this->setAxes($locked, $axisOptionTypeIds);

            if (! $locked->has_variants) {
                $locked->has_variants = true;
                // The card keeps its own prices until the first variant exists, so no observer is needed.
                $locked->saveQuietly();
                $product->has_variants = true;
                $product->syncOriginalAttribute('has_variants');
            }

            if ($currentDataValueIds !== null) {
                $first = $this->createFromCurrentData($locked, $currentDataValueIds);

                if ($switching) {
                    $this->stock->recordVariantsEnabled($locked, $ownStock, $ownReserved);
                }

                return $first;
            }

            // No variant yet: the card is sold out (stock 0) until variants exist, not "not tracked" (VR-08, D-114).
            $this->aggregator->rollupStock($locked->id);
            $product->stock_qty = 0;
            $product->reserved_qty = 0;
            $product->syncOriginalAttributes(['stock_qty', 'reserved_qty']);

            if ($switching) {
                $this->stock->recordVariantsEnabled($locked, $ownStock, $ownReserved);
            }

            return null;
        });
    }

    /**
     * BN-02, BN-07: a bundle gets no variants; a product used in a bundle as a whole would lose its unit of stock.
     *
     * @throws VariantException
     */
    private function assertNotInBundles(Product $card): void
    {
        if ($card->isBundle()) {
            throw VariantException::bundle(__('bundles.errors.no_variants'));
        }

        $guard = app(BundleGuard::class);
        $bundles = $guard->bundlesOfProducts([$card->id], onlyWithoutVariant: true);

        if ($bundles !== []) {
            throw VariantException::bundle(__('bundles.errors.variants_on_component', ['bundles' => BundleGuard::text($bundles)]));
        }
    }

    /**
     * BN-07: variants used in bundles cannot be removed.
     *
     * @throws VariantException
     */
    private function assertNoVariantInBundles(Product $card): void
    {
        // No query while no bundle exists (BN-14).
        if (! app(BundleFeatures::class)->used()) {
            return;
        }

        $guard = app(BundleGuard::class);
        $ids = ProductVariant::withTrashed()->where('product_id', $card->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $bundles = $guard->bundlesOfVariants($ids, choiceCard: $card->id);

        if ($bundles !== []) {
            throw VariantException::bundle(__('bundles.errors.variants_off_component', ['bundles' => BundleGuard::text($bundles)]));
        }
    }

    /**
     * The first variant from the card's current data: its prices (as own values) and its stock (VR-25).
     *
     * @param  list<int>  $valueIds  one option value per axis
     */
    public function createFromCurrentData(Product $product, array $valueIds, ?string $sku = null): ProductVariant
    {
        return DB::transaction(function () use ($product, $valueIds, $sku): ProductVariant {
            $card = $this->lockCard($product);
            $values = OptionValue::query()->whereIn('id', $valueIds)->get();
            $skuValue = $sku ?? $this->skus->firstFree($card->sku.$values->map(fn (OptionValue $v): string => '-'.$v->slug)->implode(''));

            return $this->create($card, [
                'values' => $valueIds,
                'sku' => $skuValue,
                'base_price' => $card->base_price,
                'cost_price' => $card->cost_price,
                'compare_at_price' => $card->compare_at_price,
                'fixed_price' => $card->fixed_price,
                'stock_qty' => $card->stock_qty,
            ]);
        });
    }

    /**
     * Switches variants off (VR-25): refused while unfinished requests contain the product. The variants and the axes are
     * deleted for good (the order lines keep their snapshots), the card goes back to its own prices and keeps the stock
     * aggregate as its own stock.
     *
     * @throws VariantException
     */
    public function disable(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $locked = $this->lockCard($product);

            if (! $locked->has_variants) {
                return;
            }

            $this->assertNoUnfinishedRequests($locked);
            $this->assertNoVariantInBundles($locked);

            // SJ-06: before the variants go, so that the rows of the card are told apart from theirs.
            $this->stock->clearReservedOfCard($locked);

            $ids = ProductVariant::withTrashed()->where('product_id', $locked->id)->pluck('id')->all();

            foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
                // Cart rows are keyed by the variant: they cannot outlive it.
                CartItem::query()->whereIn('variant_id', $chunk)->delete();
                ProductVariant::withTrashed()->whereIn('id', $chunk)->forceDelete();
            }

            DB::table('product_options')->where('product_id', $locked->id)->delete();

            // The observer prices the card from its own fields again (has_variants is dirty).
            $locked->has_variants = false;
            $locked->save();

            $product->setRawAttributes($locked->getAttributes(), true);
            $product->unsetRelation('options');
            $product->unsetRelation('variants');
        });
    }

    /**
     * VR-25: numbers of the unfinished requests (orders new/confirmed/ready/shipped, reservations new/reserved) with
     * the product.
     *
     * @return list<string>
     */
    public function unfinishedRequestNumbers(Product $product): array
    {
        return $this->unfinishedNumbers('order_items.product_id', [$product->id]);
    }

    /**
     * @param  string  $column  `order_items.product_id` or `order_items.variant_id`
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function unfinishedNumbers(string $column, array $ids): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn($column, $ids)
            ->whereNull('orders.deleted_at')
            ->where(function ($query): void {
                $query->where(fn ($q) => $q->where('orders.type', OrderType::Order->value)->whereIn('orders.status', [
                    OrderStatus::New->value, OrderStatus::Confirmed->value, OrderStatus::Ready->value, OrderStatus::Shipped->value,
                ]))->orWhere(fn ($q) => $q->where('orders.type', OrderType::Reservation->value)->whereIn('orders.status', [
                    OrderStatus::New->value, OrderStatus::Reserved->value,
                ]));
            })
            ->distinct()
            ->orderBy('orders.number')
            ->pluck('orders.number')
            ->map(fn (mixed $number): string => (string) $number)
            ->all();
    }

    /**
     * @throws VariantException
     */
    public function assertNoUnfinishedRequests(Product $product): void
    {
        $numbers = $this->unfinishedRequestNumbers($product);

        if ($numbers !== []) {
            throw VariantException::unfinishedRequests($numbers);
        }
    }

    /**
     * Creates a variant of a card with variants.
     *
     * @param  array<string, mixed>  $data  see the class description
     *
     * @throws VariantException
     * @throws ValidationException duplicate or invalid SKU
     */
    public function create(Product $product, array $data): ProductVariant
    {
        return $this->guarded(fn (): ProductVariant => DB::transaction(fn (): ProductVariant => $this->aggregator->batch(function () use ($product, $data): ProductVariant {
            $card = $this->lockCard($product);

            if (! $card->has_variants) {
                throw VariantException::notVariantCard();
            }

            $label = '';
            $valueIds = $this->validatedValues($card, (array) ($data['values'] ?? []), $label);
            $total = ProductVariant::query()->where('product_id', $card->id)->count() + 1;

            if ($total > $this->maxVariants()) {
                throw VariantException::limitExceeded($this->maxVariants(), $total);
            }

            $hash = self::comboHash(array_keys($valueIds));
            $this->purgeTrashedCombination($card, $hash);

            if (ProductVariant::query()->where('product_id', $card->id)->where('combo_hash', $hash)->exists()) {
                throw VariantException::comboExists();
            }

            $sku = $this->normalizedSku($data['sku'] ?? null);
            $this->skus->assertAvailable($sku);

            $variant = new ProductVariant(array_merge(
                ['is_active' => true, 'sort_order' => $total],
                $this->scalarFields($data),
            ));
            $variant->product_id = $card->id;
            $variant->sku = $sku;
            $variant->combo_hash = $hash;
            $variant->setRelation('product', $card);
            $variant->save();

            $this->writeValues($variant, $valueIds);

            if (array_key_exists('stock_qty', $data)) {
                $this->stock->setStock($variant, $this->normalizedStock($data['stock_qty']), StockContext::because(StockMovementReason::Initial)
                    ->withVariantLabels([$variant->id => $label]));
            }

            return $variant->unsetRelation('product');
        })));
    }

    /**
     * Updates a variant. A change of `values` re-checks the combination; `stock_qty` goes through StockService.
     *
     * @param  array<string, mixed>  $data  see the class description
     *
     * @throws VariantException
     * @throws ValidationException
     */
    public function update(ProductVariant $variant, array $data): ProductVariant
    {
        return $this->guarded(fn (): ProductVariant => DB::transaction(fn (): ProductVariant => $this->aggregator->batch(function () use ($variant, $data): ProductVariant {
            $card = $this->lockCard($variant->stockProduct());
            /** @var ProductVariant $locked */
            $locked = ProductVariant::withTrashed()->whereKey($variant->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('product', $card);

            $label = null;

            if (array_key_exists('values', $data)) {
                $label = '';
                $valueIds = $this->validatedValues($card, (array) $data['values'], $label);
                $hash = self::comboHash(array_keys($valueIds));

                if ($hash !== $locked->combo_hash) {
                    $this->purgeTrashedCombination($card, $hash);

                    if (ProductVariant::query()->where('product_id', $card->id)->where('combo_hash', $hash)->where('id', '!=', $locked->id)->exists()) {
                        throw VariantException::comboExists();
                    }

                    $locked->combo_hash = $hash;
                    $this->writeValues($locked, $valueIds);
                }
            }

            if (array_key_exists('sku', $data)) {
                $sku = $this->normalizedSku($data['sku']);

                if ($sku !== $locked->sku) {
                    $this->skus->assertAvailable($sku, $locked);
                    $locked->sku = $sku;
                }
            }

            $locked->fill($this->scalarFields($data));
            $locked->save();

            if (array_key_exists('stock_qty', $data)) {
                $context = StockContext::because(StockMovementReason::Manual);
                $this->stock->setStock($locked, $this->normalizedStock($data['stock_qty']),
                    $label === null ? $context : $context->withVariantLabels([$locked->id => $label]));
            }

            $variant->setRawAttributes(ProductVariant::withTrashed()->whereKey($locked->id)->firstOrFail()->getAttributes(), true);

            return $variant;
        })));
    }

    /**
     * Soft-deletes a variant (VR-03). A variant that holds a reservation keeps its row, so the hold is still released.
     */
    public function delete(ProductVariant $variant): void
    {
        DB::transaction(function () use ($variant): void {
            $this->lockCard($variant->stockProduct());
            $variant->delete();
        });
    }

    /**
     * Copies a variant under other option values (the same combination cannot exist twice): SKU «{sku}-copy» made unique
     * through SkuGuard, stock zeroed (null stays null), prices, barcode excluded, activity and order copied.
     *
     * @param  list<int>  $valueIds  one option value per axis, a combination that does not exist yet
     *
     * @throws VariantException
     */
    public function duplicate(ProductVariant $source, array $valueIds): ProductVariant
    {
        return DB::transaction(function () use ($source, $valueIds): ProductVariant {
            $card = $this->lockCard($source->stockProduct());

            return $this->create($card, [
                'values' => $valueIds,
                'sku' => $this->skus->firstFree($source->sku, '-copy'),
                'barcode' => null,
                'base_price' => $source->base_price,
                'cost_price' => $source->cost_price,
                'compare_at_price' => $source->compare_at_price,
                'fixed_price' => $source->fixed_price,
                'stock_qty' => $source->stock_qty === null ? null : 0,
                'low_stock_threshold' => $source->low_stock_threshold,
                'is_active' => $source->is_active,
                'sort_order' => $source->sort_order,
            ]);
        });
    }

    /**
     * Bulk «Задать остаток» (VR-24), in batches of 100.
     *
     * @param  list<int>  $variantIds
     * @return int number of variants updated
     */
    public function bulkSetStock(array $variantIds, ?int $qty): int
    {
        $qty = $this->normalizedStock($qty);

        // SJ-03: the labels of a whole chunk are looked up at once.
        $labels = [];
        /** @param Collection<int, ProductVariant> $variants */
        $lookUp = function (iterable $variants) use (&$labels): void {
            $labels = app(VariantLabel::class)->forMany($variants);
        };

        return $this->bulk($variantIds, function (ProductVariant $variant) use ($qty, &$labels): void {
            $this->stock->setStock($variant, $qty, StockContext::because(StockMovementReason::Bulk)->withVariantLabels($labels));
        }, $lookUp);
    }

    /**
     * Bulk «Задать цену» (VR-24): one price column of the variants (null = inherit the card), in batches of 100.
     *
     * @param  list<int>  $variantIds
     * @param  string  $field  one of {@see PRICE_FIELDS}
     * @return int number of variants updated
     *
     * @throws VariantException
     */
    public function bulkSetPrice(array $variantIds, string $field, ?string $price): int
    {
        if (! in_array($field, self::PRICE_FIELDS, true)) {
            throw VariantException::priceInvalid($field);
        }

        $price = $this->normalizedPrice($price, $field);

        return $this->bulk($variantIds, function (ProductVariant $variant) use ($field, $price): void {
            $variant->{$field} = $price;
            $variant->save();
        });
    }

    /**
     * Bulk «Задать порог «мало»» (LS-02): null = the card's or the shop-wide one, 0 = do not watch.
     *
     * @param  list<int>  $variantIds
     * @return int number of variants updated
     */
    public function bulkSetThreshold(array $variantIds, ?int $threshold): int
    {
        $threshold = $threshold === null ? null : max($threshold, 0);

        return $this->bulk($variantIds, function (ProductVariant $variant) use ($threshold): void {
            $variant->low_stock_threshold = $threshold;
            $variant->save();
        });
    }

    /**
     * Bulk «Активировать/скрыть» (VR-24), in batches of 100.
     *
     * @param  list<int>  $variantIds
     * @return int number of variants updated
     */
    public function bulkSetActive(array $variantIds, bool $active): int
    {
        return $this->bulk($variantIds, function (ProductVariant $variant) use ($active): void {
            $variant->is_active = $active;
            $variant->save();
        });
    }

    /**
     * @param  list<int>  $variantIds
     * @param  callable(ProductVariant): void  $apply
     */
    private function bulk(array $variantIds, callable $apply, ?callable $prepare = null): int
    {
        $count = 0;

        foreach (array_chunk(array_values(array_unique(array_map('intval', $variantIds))), self::CHUNK_SIZE) as $chunk) {
            // The card aggregates are refreshed at the end of the chunk, inside its transaction (card rows locked first).
            DB::transaction(function () use ($chunk, $apply, $prepare, &$count): void {
                $this->aggregator->batch(function () use ($chunk, $apply, $prepare, &$count): void {
                    $variants = ProductVariant::query()->whereIn('id', $chunk)->orderBy('id')->get();

                    // Card rows first, ascending (19.5), then the variants one by one.
                    $cards = Product::withTrashed()->whereIn('id', $variants->pluck('product_id')->unique()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                    if ($prepare !== null) {
                        $prepare($variants);
                    }

                    foreach ($variants as $variant) {
                        $variant->setRelation('product', $cards->get($variant->product_id));
                        $apply($variant);
                        $count++;
                    }
                });
            });
        }

        return $count;
    }

    /**
     * Runs a write outside any transaction of its own and turns unique-index races into ordinary errors: `sku` becomes
     * a ValidationException (SkuGuard), `combo_hash` a VariantException.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guarded(callable $write): mixed
    {
        try {
            return $this->skus->guard($write);
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'combo_hash')) {
                throw VariantException::comboExists();
            }

            throw $e;
        }
    }

    /**
     * @return Product the locked card
     */
    private function lockCard(Product $product): Product
    {
        return Product::withTrashed()->whereKey($product->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Option values of a variant checked against the axes: exactly one per axis (VR-03).
     *
     * @param  array<int, mixed>  $valueIds
     * @return array<int, int> option type id by option value id
     *
     * @throws VariantException
     */
    private function validatedValues(Product $card, array $valueIds, string &$label = ''): array
    {
        $axisIds = DB::table('product_options')->where('product_id', $card->id)->orderBy('sort_order')->orderBy('option_type_id')
            ->pluck('option_type_id')->map(fn (mixed $id): int => (int) $id)->all();
        $ids = array_values(array_unique(array_map('intval', $valueIds)));

        if ($axisIds === [] || count($ids) !== count($axisIds)) {
            throw VariantException::valuesInvalid();
        }

        $rows = DB::table('option_values as ov')->join('option_types as ot', 'ot.id', '=', 'ov.option_type_id')
            ->whereIn('ov.id', $ids)->get(['ov.id', 'ov.option_type_id', 'ov.value', 'ot.name'])->keyBy('id');
        $types = $rows->map(fn (object $row): int => (int) $row->option_type_id)->all();

        if (count($types) !== count($ids) || count(array_unique($types)) !== count($axisIds) || array_diff(array_values($types), $axisIds) !== []) {
            throw VariantException::valuesInvalid();
        }

        // SJ-03: the label the stock journal records, from the rows just read (the format of VariantLabel).
        $byAxis = $rows->sortBy(fn (object $row): int => (int) array_search((int) $row->option_type_id, $axisIds, true));
        $label = $byAxis->map(fn (object $row): string => __('variants.label.pair', ['option' => $row->name, 'value' => $row->value]))
            ->implode(__('variants.label.separator'));

        return $types;
    }

    /**
     * @param  array<int, int>  $types  option type id by option value id
     */
    private function writeValues(ProductVariant $variant, array $types): void
    {
        ProductVariantValue::query()->where('variant_id', $variant->id)->toBase()->delete();

        foreach ($types as $valueId => $typeId) {
            ProductVariantValue::query()->create(['variant_id' => $variant->id, 'option_type_id' => $typeId, 'option_value_id' => $valueId]);
        }

        $variant->unsetRelation('values');
    }

    /**
     * A variant that was soft-deleted on its own still occupies its combination; recreating the combination removes it
     * for good (the order lines keep their snapshots).
     */
    private function purgeTrashedCombination(Product $card, string $hash): void
    {
        $ids = ProductVariant::onlyTrashed()->where('product_id', $card->id)->where('combo_hash', $hash)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        // The old variant would vanish for good: not while an unfinished request still points at it (VR-25 message).
        $numbers = $this->unfinishedNumbers('order_items.variant_id', $ids);

        if ($numbers !== []) {
            throw VariantException::unfinishedRequests($numbers);
        }

        CartItem::query()->whereIn('variant_id', $ids)->delete();
        // BN-07: a deleted variant a bundle still names keeps its row.
        $bundles = app(BundleGuard::class)->bundlesOfVariants(array_map('intval', $ids));

        if ($bundles !== []) {
            throw VariantException::bundle(__('bundles.errors.variants_off_component', ['bundles' => BundleGuard::text($bundles)]));
        }

        ProductVariant::onlyTrashed()->whereIn('id', $ids)->forceDelete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> fillable scalar fields present in the data, normalized
     */
    private function scalarFields(array $data): array
    {
        $fields = Arr::only($data, ['barcode', 'is_active', 'sort_order', 'low_stock_threshold', 'weight_g', 'length_mm', 'width_mm', 'height_mm', ...self::PRICE_FIELDS]);

        if (array_key_exists('low_stock_threshold', $fields)) {
            $fields['low_stock_threshold'] = $fields['low_stock_threshold'] === null || $fields['low_stock_threshold'] === ''
                ? null
                : max((int) $fields['low_stock_threshold'], 0);
        }

        if (array_key_exists('barcode', $fields)) {
            $barcode = trim((string) $fields['barcode']);
            $fields['barcode'] = $barcode === '' ? null : mb_substr($barcode, 0, 32);
        }

        foreach (self::PRICE_FIELDS as $field) {
            if (array_key_exists($field, $fields)) {
                $fields[$field] = $this->normalizedPrice($fields[$field] === null ? null : (string) $fields[$field], $field);
            }
        }

        return $fields;
    }

    /**
     * @throws ValidationException an empty SKU
     */
    private function normalizedSku(mixed $sku): string
    {
        $sku = trim((string) $sku);

        if ($sku === '') {
            throw ValidationException::withMessages(['sku' => __('variants.errors.sku_required')]);
        }

        return $sku;
    }

    /**
     * @throws VariantException
     */
    private function normalizedPrice(?string $price, string $field): ?string
    {
        if ($price === null || trim($price) === '') {
            return null;
        }

        try {
            $kopecks = Money::fromRubles($price);
        } catch (InvalidArgumentException) {
            throw VariantException::priceInvalid($field);
        }

        if ($kopecks < 0 || $kopecks > 999_999_999_999) {
            throw VariantException::priceInvalid($field);
        }

        return Money::toRubles($kopecks);
    }

    /**
     * @throws VariantException
     */
    private function normalizedStock(mixed $qty): ?int
    {
        if ($qty === null || $qty === '') {
            return null;
        }

        if (! is_numeric($qty) || (int) $qty < 0 || (int) $qty != $qty) {
            throw VariantException::stockInvalid();
        }

        return (int) $qty;
    }
}
