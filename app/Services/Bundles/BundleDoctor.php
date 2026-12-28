<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceMode;
use App\Enums\OrderType;
use App\Enums\ProductKind;
use App\Models\Product;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * NF-142: the invariants of the bundles for `shop:doctor`, checked on samples of {@see SAMPLE} rows. Reads only.
 */
final class BundleDoctor
{
    public const SAMPLE = 200;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleAvailability $availability,
        private readonly BundleChoice $choice,
    ) {}

    /**
     * @return array{cards: bool, problems: array<string, list<string>>} problem key => up to five articles or order numbers
     */
    public function run(): array
    {
        $cards = DB::table('products')->where('kind', ProductKind::Bundle->value)->exists();

        if (! $cards && ! $this->features->used()) {
            return ['cards' => false, 'problems' => []];
        }

        $problems = [
            // BN-14: without the mark the bundles are neither sold nor protected; `shop:bundles` restores it.
            'mark' => $cards && ! $this->features->used() ? [''] : [],
            ...$this->snapshots(),
            'variants' => $this->skus(DB::table('products as b')->where('b.kind', ProductKind::Bundle->value)->where(fn ($query) => $query
                ->where('b.has_variants', true)
                ->orWhereExists(fn ($sub) => $sub->from('product_variants')->whereColumn('product_variants.product_id', 'b.id')->whereNull('product_variants.deleted_at')))),
            'journal' => $this->skus(DB::table('products as b')->where('b.kind', ProductKind::Bundle->value)
                ->whereExists(fn ($query) => $query->from('stock_movements')->whereColumn('stock_movements.product_id', 'b.id'))),
            'cache' => $this->features->active() ? $this->staleCaches() : [],
            ...$this->choices(),
        ];

        return ['cards' => true, 'problems' => array_filter($problems, fn (array $found): bool => $found !== [])];
    }

    /**
     * NF-161: the invariants of choosable rows and of the choices made with them.
     *
     * @return array<string, list<string>>
     */
    private function choices(): array
    {
        $open = fn (): Builder => DB::table('bundle_items as i')->join('products as b', 'b.id', '=', 'i.bundle_id')->where('i.choice', '!=', BundleChoiceMode::None->value);

        return [
            // A choosable row names a card, never one of its variants.
            'choice_rows' => $this->skus($open()->whereNotNull('i.variant_id')),
            // A list belongs to a `list` row and holds variants of its card.
            'choice_lists' => $this->skus(DB::table('bundle_item_variants as e')
                ->join('bundle_items as i', 'i.id', '=', 'e.bundle_item_id')
                ->join('product_variants as v', 'v.id', '=', 'e.variant_id')
                ->join('products as b', 'b.id', '=', 'i.bundle_id')
                ->where(fn ($query) => $query->where('i.choice', '!=', BundleChoiceMode::List->value)->orWhereColumn('v.product_id', '!=', 'i.product_id'))),
            'choice_flag' => $this->skus(DB::table('products as b')->where('b.kind', ProductKind::Bundle->value)->where(fn ($query) => $query
                ->where(fn ($flag) => $flag->where('b.bundle_has_choice', true)->whereNotExists($this->openRowsOf(...)))
                ->orWhere(fn ($flag) => $flag->where('b.bundle_has_choice', false)->whereExists($this->openRowsOf(...))))),
            'choice_snapshot' => $this->unmatchedChoices(),
            'choice_stray' => $this->skus(DB::table('cart_items as c')->join('products as b', 'b.id', '=', 'c.product_id')
                ->where('c.bundle_choice', '!=', '')->where('b.kind', '!=', ProductKind::Bundle->value)),
            // While the choice is off every such line waits for it: that is no fault.
            'choice_cart' => $this->features->choiceAllowed() ? $this->invalidCartChoices() : [],
        ];
    }

    private function openRowsOf(Builder $query): void
    {
        $query->from('bundle_items')->whereColumn('bundle_items.bundle_id', 'b.id')->where('bundle_items.choice', '!=', BundleChoiceMode::None->value);
    }

    /**
     * Every pair of the choice of a sold line is a row of its composition: nothing was sold unresolved.
     *
     * @return list<string> order numbers
     */
    private function unmatchedChoices(): array
    {
        $lines = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->whereNotNull('i.bundle_choice')->where('i.is_bundle', true)->where('o.type', '!=', OrderType::Inquiry->value)
            ->orderByDesc('i.id')->limit(self::SAMPLE)->get(['i.id', 'i.bundle_choice', 'o.number']);

        if ($lines->isEmpty()) {
            return [];
        }

        $rows = [];

        foreach (DB::table('order_item_components')->whereIn('order_item_id', $lines->pluck('id')->all())->get(['order_item_id', 'product_id', 'variant_id', 'variant_label']) as $row) {
            // A variant deleted for good keeps its label.
            $rows[$row->order_item_id][(int) $row->product_id] = $row->variant_id === null ? ($row->variant_label === null ? 0 : -1) : (int) $row->variant_id;
        }

        $found = [];

        foreach ($lines as $line) {
            foreach (BundleChoice::parse((string) $line->bundle_choice) as $productId => $variantId) {
                $sold = $rows[$line->id][$productId] ?? null;

                // Null: the card itself was deleted for good.
                if ($sold !== null && $sold !== -1 && $sold !== $variantId) {
                    $found[] = (string) $line->number;
                }
            }
        }

        return array_slice(array_values(array_unique($found)), 0, 5);
    }

    /**
     * Cart lines whose choice their bundle no longer accepts (the buyer is asked to choose again).
     *
     * @return list<string> articles
     */
    private function invalidCartChoices(): array
    {
        $lines = DB::table('cart_items as c')->join('products as b', 'b.id', '=', 'c.product_id')
            ->where('b.kind', ProductKind::Bundle->value)
            ->where(fn ($query) => $query->where('c.bundle_choice', '!=', '')->orWhere('b.bundle_has_choice', true))
            ->orderByDesc('c.id')->limit(self::SAMPLE)->get(['c.bundle_choice', 'b.id', 'b.sku']);

        if ($lines->isEmpty()) {
            return [];
        }

        $quotes = $this->availability->quote(array_values(array_unique($lines->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())));
        $found = [];

        foreach ($lines as $line) {
            $quote = $quotes[(int) $line->id] ?? null;

            // A bundle that cannot be sold at all has its own reason.
            if ($quote !== null && $quote->issue === null && $this->choice->resolve($quote->parts, BundleChoice::parse((string) $line->bundle_choice)) === null) {
                $found[] = (string) $line->sku;
            }
        }

        return array_slice(array_values(array_unique($found)), 0, 5);
    }

    /**
     * @return list<string>
     */
    private function skus(Builder $query): array
    {
        return array_values($query->limit(5)->pluck('b.sku')->map(fn (mixed $sku): string => (string) $sku)->all());
    }

    /**
     * The latest sold bundle lines: each has its composition (an inquiry has none, BN-15), the amounts add up to the line
     * total, the quantities follow the line and the applied and returned ones fit them.
     *
     * @return array{snapshot_missing: list<string>, amounts: list<string>, quantities: list<string>} order numbers
     */
    private function snapshots(): array
    {
        $lines = DB::table('order_items as i')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->where('i.is_bundle', true)
            ->where('o.type', '!=', OrderType::Inquiry->value)
            ->orderByDesc('i.id')
            ->limit(self::SAMPLE)
            ->get(['i.id', 'i.qty', 'i.total', 'o.number'])
            ->keyBy('id');
        $rows = DB::table('order_item_components')->whereIn('order_item_id', $lines->keys()->all())
            ->get(['order_item_id', 'amount', 'qty', 'unit_qty', 'stock_applied_qty', 'returned_qty']);
        $sums = [];
        $found = ['snapshot_missing' => [], 'amounts' => [], 'quantities' => []];

        foreach ($rows as $row) {
            $line = $lines->get($row->order_item_id);
            $sums[$row->order_item_id] = ($sums[$row->order_item_id] ?? 0) + Money::fromRubles((string) $row->amount);

            if ((int) $row->qty !== (int) $row->unit_qty * (int) $line->qty || (int) $row->stock_applied_qty > (int) $row->qty || (int) $row->returned_qty > (int) $row->qty) {
                $found['quantities'][] = (string) $line->number;
            }
        }

        foreach ($lines as $id => $line) {
            if (! isset($sums[$id])) {
                $found['snapshot_missing'][] = (string) $line->number;
            } elseif ($sums[$id] !== Money::fromRubles((string) $line->total)) {
                $found['amounts'][] = (string) $line->number;
            }
        }

        return array_map(fn (array $numbers): array => array_slice(array_values(array_unique($numbers)), 0, 5), $found);
    }

    /**
     * The cached figures equal the calculated ones (BN-13); `shop:bundles` repairs them.
     *
     * @return list<string> articles
     */
    private function staleCaches(): array
    {
        $bundles = Product::query()->where('kind', ProductKind::Bundle->value)->inRandomOrder()->limit(self::SAMPLE)->get();
        $quotes = $this->availability->quote($bundles->modelKeys(), $bundles);
        $stale = [];

        foreach ($bundles as $bundle) {
            if (! isset($quotes[$bundle->id])) {
                continue;
            }

            // The cache mirrors the raw figures of the units, whatever the shop's stock tracking says.
            $quote = $this->availability->evaluate($bundle, $quotes[$bundle->id]->parts, true);

            if ($bundle->stock_qty !== $quote->qty || $bundle->reserved_qty !== 0 || $bundle->bundle_issue !== $quote->issue) {
                $stale[] = (string) $bundle->sku;
            }
        }

        return array_slice($stale, 0, 5);
    }
}
