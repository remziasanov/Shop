<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Exceptions\SalesException;
use App\Models\CustomerGroup;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleAllocator;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundlePricer;
use App\Services\Bundles\BundleQuote;
use App\Services\Pricing\PriceResolver;
use App\Services\Stock\StockChange;
use App\Services\Stock\StockEffect;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * The bundle lines of the order editor and of manual orders (BN-40, BN-41): the composition of a line comes from its
 * snapshot, of an added one from the catalog; the figures and the snapshot rows that a save writes. Nothing here runs
 * for an order without a bundle.
 */
final class EditorBundles
{
    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleAvailability $availability,
        private readonly BundleAllocator $allocator,
        private readonly BundlePricer $pricer,
        private readonly PriceResolver $resolver,
        private readonly BundleChoice $choice,
    ) {}

    /**
     * BN-40: the live quote of a bundle that may be added now: the switch and the mark, the card active, no reason of
     * BN-06. Also puts the live figures (and weight) on the card. A bundle with choosable rows needs `$choice` (BN-67):
     * the quote then holds the chosen variants and its own copy of the card.
     *
     * @param  array<int, int>  $choice  variant id by card id
     *
     * @throws SalesException
     */
    public function quoteNew(Product $bundle, array $choice = []): BundleQuote
    {
        if (! $this->features->active() || $bundle->trashed() || ! $bundle->is_active || $bundle->price_on_request || $bundle->has_variants) {
            throw new SalesException(__('bundles.errors.editor_unavailable', ['name' => $bundle->name]));
        }

        $quote = $this->availability->quote([$bundle->id], [$bundle])[$bundle->id];
        $this->availability->hydrate($bundle, $quote);

        if ($quote->issue !== null) {
            throw new SalesException(__('bundles.errors.editor_unavailable', ['name' => $bundle->name]));
        }

        if ($choice === [] && BundleChoice::open($quote->parts) === []) {
            return $quote;
        }

        // NF-161: a choosable row is never added unresolved.
        $resolved = $this->choice->resolve($quote->parts, $choice)
            ?? throw new SalesException($this->choice->refusal($quote->parts, $choice));

        return $this->availability->evaluate($this->choice->card($bundle, $resolved), $resolved);
    }

    /**
     * BN-67: what staff choose from when adding this bundle: the choosable rows with their allowed variants and what is
     * free of each. Empty for a bundle without a choice.
     *
     * @return list<array{product: int, name: string, options: array<int, string>}>
     *
     * @throws SalesException the bundle cannot be added at all
     */
    public function choosableRows(Product $bundle): array
    {
        if (! $bundle->bundle_has_choice || ! $this->features->choiceAllowed()) {
            return [];
        }

        if (! $this->features->active() || $bundle->trashed() || ! $bundle->is_active) {
            throw new SalesException(__('bundles.errors.editor_unavailable', ['name' => $bundle->name]));
        }

        $quote = $this->availability->quote([$bundle->id], [$bundle])[$bundle->id];
        $rows = [];

        foreach (BundleChoice::open($quote->parts) as $part) {
            $options = [];

            foreach ($part->options as $option) {
                $unit = $option->unit();
                $free = $unit?->stock_qty === null ? null : max($unit->stock_qty - $unit->reserved_qty, 0);
                $label = (string) ($option->label ?? $option->variant?->sku);
                $options[(int) $option->variantId] = $free === null ? $label : __('bundles.choice.admin.stock_of', ['label' => $label, 'stock' => $free]);
            }

            $rows[] = ['product' => $part->productId, 'name' => $part->product->name ?? '', 'options' => $options];
        }

        return $rows;
    }

    /**
     * The card of a bundle line that is being added, with the weight of the chosen variants; the card as it is when the
     * choice is not accepted.
     *
     * @param  array<int, int>  $choice
     */
    public function chosenCard(Product $bundle, array $choice): Product
    {
        $quote = $this->availability->quote([$bundle->id], [$bundle])[$bundle->id] ?? null;
        $resolved = $quote === null ? null : $this->choice->resolve($quote->parts, $choice);

        return $resolved === null ? $bundle : $this->choice->card($bundle, $resolved);
    }

    /**
     * «Турка × 1, Кофе 250 г × 2» of the current composition, for the form; with a choice, its variants.
     *
     * @param  array<int, int>  $choice
     */
    public function describe(Product $bundle, array $choice = []): ?string
    {
        if (! $this->features->active()) {
            return null;
        }

        $quote = $this->availability->quote([$bundle->id], [$bundle])[$bundle->id];

        $parts = $choice === [] ? $quote->parts : ($this->choice->resolve($quote->parts, $choice) ?? $quote->parts);

        return $parts === [] ? null : implode(', ', array_map(
            fn ($part): string => __('bundles.part_line', ['name' => $part->name(), 'qty' => $part->qty]),
            $parts,
        ));
    }

    /**
     * The composition of an added line, from the current catalog.
     */
    public function fromQuote(BundleQuote $quote, CustomerGroup $group, string $choice = ''): PlannedBundle
    {
        $components = [];
        $sum = 0;

        foreach ($quote->parts as $position => $part) {
            $unit = $part->unit() ?? throw new SalesException(__('bundles.errors.editor_unavailable', ['name' => $quote->bundle->name]));
            $product = $part->product ?? throw new SalesException(__('bundles.errors.editor_unavailable', ['name' => $quote->bundle->name]));
            $variant = $part->variant;
            $price = $this->resolver->resolve($unit, $group, 1)->unitPrice;
            $sum += $price * $part->qty;

            $components[] = new PlannedComponent(
                null,
                $product->id,
                $variant?->id,
                $part->qty,
                Str::limit($product->name, 500, ''),
                $variant === null ? null : (mb_substr((string) $part->label, 0, 150) ?: null),
                $variant !== null ? $variant->sku : $product->sku,
                $product->unit,
                $variant->cost_price ?? $product->cost_price,
                $price,
                false,
                $position,
            );
        }

        return new PlannedBundle($components, $this->pricer->cost($quote->parts), $sum, $quote->bundle->bundle_version, $choice);
    }

    /**
     * The compositions of stored bundle lines, from their snapshots, with the units of the catalog read in two queries.
     *
     * @param  list<OrderItem>  $items  bundle lines with `components` loaded
     * @return array<int, PlannedBundle> by order item id
     */
    public function fromSnapshots(array $items, CustomerGroup $group): array
    {
        $rows = [];

        foreach ($items as $item) {
            foreach ($item->components as $component) {
                $rows[] = $component;
            }
        }

        $productIds = array_values(array_unique(array_filter(array_map(fn (OrderItemComponent $row): ?int => $row->product_id, $rows))));
        $variantIds = array_values(array_unique(array_filter(array_map(fn (OrderItemComponent $row): ?int => $row->variant_id, $rows))));
        $products = $productIds === [] ? collect() : Product::withTrashed()->whereIn('id', $productIds)->get()->keyBy('id');
        $variants = $variantIds === [] ? collect() : ProductVariant::withTrashed()->whereIn('id', $variantIds)->get()->keyBy('id');

        foreach ($variants as $variant) {
            $card = $products->get($variant->product_id);

            if ($card !== null) {
                $variant->setRelation('product', $card);
            }
        }

        $units = [...$products->values()->all(), ...$variants->values()->all()];
        $book = $units === [] ? null : $this->resolver->preload($units, $group);
        $bundles = [];

        foreach ($items as $item) {
            $components = [];
            $sum = 0;
            $known = true;

            foreach ($item->components as $position => $row) {
                $product = $row->product_id === null ? null : $products->get($row->product_id);
                $variant = $row->variant_id === null ? null : $variants->get($row->variant_id);
                $unit = $row->variant_id !== null || $row->variant_label !== null ? $variant : $product;
                $price = $unit === null || ($unit instanceof Product && $unit->has_variants) ? null : $this->resolver->resolve($unit, $group, 1, $book)->unitPrice;
                $gone = $product === null || $product->trashed()
                    || ($row->variant_id === null ? $product->has_variants || $row->variant_label !== null : $variant === null || $variant->trashed());
                $known = $known && $price !== null;
                $sum += (int) $price * $row->unit_qty;

                $components[] = new PlannedComponent(
                    $row, $row->product_id, $row->variant_id, $row->unit_qty, $row->name, $row->variant_label, $row->sku, $row->unit,
                    $row->cost_price, $price, $gone, $position,
                );
            }

            $bundles[$item->id] = new PlannedBundle(
                $components,
                $item->cost_price === null ? null : Money::fromRubles($item->cost_price),
                $known ? $sum : null,
            );
        }

        return $bundles;
    }

    /**
     * BN-21: the «old price» a code or a rule sees for a bundle line sold at its list price. With a part gone from the
     * database its sum cannot be told: the line then counts as discounted, so a code without the flag stays off it.
     */
    public function oldPrice(PlannedBundle $bundle, int $price): ?int
    {
        if (! $this->features->countsAsDiscounted()) {
            return null;
        }

        $sum = $bundle->sum ?? max(
            $price + 1,
            array_sum(array_map(fn (PlannedComponent $part): int => (int) $part->price * $part->unitQty, $bundle->components)),
        );

        return $sum > $price ? $sum : null;
    }

    /**
     * BN-41: the quantity of a line cannot grow while a component of its snapshot is gone.
     *
     * @throws SalesException
     */
    public function assertMayGrow(PlannedBundle $bundle, string $label): void
    {
        foreach ($bundle->components as $part) {
            if ($part->gone) {
                throw new SalesException(__('bundles.errors.editor_grow', ['bundle' => $label, 'name' => $part->displayName()]));
            }
        }
    }

    /**
     * The stock changes of a plan for its bundle lines, one per component (BN-41): Δ bundles × pieces in one bundle.
     *
     * @return list<StockChange>
     */
    public function stockChanges(EditPlan $plan): array
    {
        $changes = [];

        foreach ($plan->lines as $index => $line) {
            if ($line->bundle === null) {
                continue;
            }

            $sku = $line->item->sku ?? $line->product->sku ?? '';

            foreach ($line->bundle->components as $part) {
                if (! $this->isStockRow($part)) {
                    continue;
                }

                $changes[] = new StockChange(
                    'b:'.$index.':'.$part->position, (int) $part->productId, $part->variantId,
                    $part->row->qty ?? 0, $part->unitQty * $line->qty, $part->row->stock_applied_qty ?? 0, $part->row, $sku,
                );
            }
        }

        foreach ($plan->removed as $item) {
            foreach ($plan->removedBundles[$item->id]->components ?? [] as $part) {
                if ($this->isStockRow($part)) {
                    // The row goes with its line: only the stock is given back.
                    $changes[] = new StockChange(
                        'x:'.$item->id.':'.$part->position, (int) $part->productId, $part->variantId,
                        $part->row->qty ?? 0, 0, $part->row->stock_applied_qty ?? 0, null, $item->sku,
                    );
                }
            }
        }

        return $changes;
    }

    /** A hard deleted product, or variant, is nothing to take from or give back to. */
    private function isStockRow(PlannedComponent $part): bool
    {
        return $part->productId !== null && ($part->variantId !== null || $part->variantLabel === null);
    }

    public static function isBundleKey(int|string $key): bool
    {
        return is_string($key) && (str_starts_with($key, 'b:') || str_starts_with($key, 'x:'));
    }

    /**
     * BN-33: the shares of every bundle line in its total. A line whose quantity and total stay keeps them; a changed
     * or added one is split again by the catalog price of a piece × pieces, never by the old shares: after a tiny price
     * those have lost their proportions. Only when a component is gone from the database, so that its price is unknown,
     * the shares the line had are the bases.
     */
    public function allocate(EditPlan $plan): void
    {
        foreach ($plan->lines as $line) {
            $bundle = $line->bundle;

            if ($bundle === null) {
                continue;
            }

            if ($line->item !== null && $line->qty === $line->oldQty && ! $line->priceChanged()) {
                $bundle->amounts = array_map(fn (PlannedComponent $part): int => Money::fromRubles((string) $part->row?->amount), $bundle->components);

                continue;
            }

            $priced = array_filter($bundle->components, fn (PlannedComponent $part): bool => $part->price === null) === [];

            $bundle->amounts = $this->allocator->allocate($line->total(), array_map(fn (PlannedComponent $part): array => [
                'base' => $priced || $part->row === null ? (int) $part->price * $part->unitQty : Money::fromRubles($part->row->amount),
                'units' => $part->unitQty,
            ], $bundle->components));
        }
    }

    /**
     * NF-142: the products of every stock change and the bundle cards of the plan in one ascending query, then the
     * variants, before anything else locks a part of them. Added lines are checked again on the locked rows (BN-34).
     * Nothing for a plan without a bundle.
     *
     * @throws SalesException
     */
    public function lock(EditPlan $plan): void
    {
        $bundleIds = [];

        foreach ($plan->lines as $line) {
            if ($line->bundle !== null && $line->product !== null) {
                $bundleIds[] = $line->product->id;
            }
        }

        foreach ($plan->removed as $item) {
            if ($item->is_bundle && $item->product_id !== null) {
                $bundleIds[] = (int) $item->product_id;
            }
        }

        if ($bundleIds === [] && ! $this->hasBundle($plan)) {
            return;
        }

        $productIds = array_map(fn (StockChange $change): int => $change->productId, $plan->stockChanges);
        $products = Product::withTrashed()->whereIn('id', array_values(array_unique([...$productIds, ...$bundleIds])))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $variantIds = array_values(array_unique(array_filter(array_map(fn (StockChange $change): ?int => $change->variantId, $plan->stockChanges))));
        $variants = $variantIds === [] ? collect() : ProductVariant::withTrashed()->whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // An added bundle is sold by the switches of this moment, not of when the plan was built.
        if (array_filter($plan->lines, fn (PlannedLine $line): bool => $line->item === null && $line->bundle !== null) !== []) {
            $this->features->syncUnderLock();
        }

        foreach ($plan->lines as $line) {
            if ($line->item !== null || $line->bundle === null || $line->product === null) {
                continue;
            }

            $card = $products->get($line->product->id);
            $stale = ! $this->features->active() || $card === null || $card->trashed() || ! $card->is_active || ! $card->isBundle()
                || $card->bundle_version !== $line->bundle->version
                // BN-56: the choice switched off meanwhile.
                || ($line->bundle->choice !== '' && ! $this->features->choiceAllowed());

            foreach ($line->bundle->components as $part) {
                $product = $products->get((int) $part->productId);
                $variant = $part->variantId === null ? null : $variants->get($part->variantId);
                $stale = $stale || $product === null || $product->trashed() || ! $product->is_active || $product->price_on_request
                    || ($part->variantId === null ? $product->has_variants : $variant === null || $variant->trashed() || ! $variant->is_active || (int) $variant->product_id !== (int) $part->productId);
            }

            if ($stale) {
                throw new SalesException(__('bundles.errors.editor_changed', ['name' => $line->label]));
            }
        }
    }

    private function hasBundle(EditPlan $plan): bool
    {
        foreach ($plan->lines as $line) {
            if ($line->bundle !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * BN-32: the applied quantity of a component after the save.
     */
    private function applied(EditPlan $plan, int $index, PlannedComponent $part, int $qty): int
    {
        return $plan->effectFor('b:'.$index.':'.$part->position)->appliedQty ?? min($part->row->stock_applied_qty ?? 0, $qty);
    }

    /**
     * The number of complete bundles taken from stock, for the line itself.
     */
    public function appliedBundles(EditPlan $plan, int $index): int
    {
        $line = $plan->lines[$index];
        $counts = array_map(
            fn (PlannedComponent $part): int => intdiv($this->applied($plan, $index, $part, $part->unitQty * $line->qty), max($part->unitQty, 1)),
            $line->bundle->components ?? [],
        );

        return $counts === [] ? 0 : min($counts);
    }

    /**
     * Writes the snapshot rows of every bundle line: stored ones are updated, those of added lines inserted together.
     *
     * @param  array<int, OrderItem>  $items  the saved line by plan index
     */
    public function persist(EditPlan $plan, array $items): void
    {
        $inserts = [];

        foreach ($plan->lines as $index => $line) {
            if ($line->bundle === null) {
                continue;
            }

            foreach ($line->bundle->components as $number => $part) {
                $qty = $part->unitQty * $line->qty;
                $amount = Money::toRubles($line->bundle->amounts[$number]);
                $applied = $this->applied($plan, $index, $part, $qty);

                if ($part->row !== null) {
                    $part->row->forceFill(['qty' => $qty, 'amount' => $amount, 'stock_applied_qty' => $applied])->save();

                    continue;
                }

                $inserts[] = [
                    'order_item_id' => $items[$index]->id,
                    'product_id' => $part->productId,
                    'variant_id' => $part->variantId,
                    'sku' => $part->sku,
                    'name' => $part->name,
                    'variant_label' => $part->variantLabel,
                    'unit' => $part->unit,
                    'unit_qty' => $part->unitQty,
                    'qty' => $qty,
                    'amount' => $amount,
                    'cost_price' => $part->cost,
                    'stock_applied_qty' => $applied,
                    'returned_qty' => 0,
                    'position' => $part->position,
                ];
            }
        }

        if ($inserts !== []) {
            OrderItemComponent::query()->insert($inserts);
        }
    }

    /**
     * BN-41: the stock effect of each component, for the preview under the line.
     *
     * @return list<array{name: string, effect: StockEffect|null, qty: int}>
     */
    public function effects(EditPlan $plan, int $index, ?OrderItem $removed = null): array
    {
        $rows = [];
        $bundle = $removed === null ? $plan->lines[$index]->bundle : ($plan->removedBundles[$removed->id] ?? null);

        foreach ($bundle->components ?? [] as $part) {
            $qty = $removed === null ? $part->unitQty * $plan->lines[$index]->qty : 0;
            $key = $removed === null ? 'b:'.$index.':'.$part->position : 'x:'.$removed->id.':'.$part->position;
            $rows[] = ['name' => __('bundles.part_line', ['name' => $part->displayName(), 'qty' => $removed === null ? $qty : (int) $part->row?->qty]), 'effect' => $plan->effectFor($key), 'qty' => $qty];
        }

        return $rows;
    }
}
