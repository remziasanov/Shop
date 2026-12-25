<?php

declare(strict_types=1);

namespace App\Services\Bundles;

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
        ];

        return ['cards' => true, 'problems' => array_filter($problems, fn (array $found): bool => $found !== [])];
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
