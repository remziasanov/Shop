<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\StockDocumentType;
use App\Enums\StocktakeStatus;
use App\Enums\StocktakeUncounted;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Support\Money;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The discrepancy report (IV-08). Everything is computed from the snapshot of the lines, so it reads the same before
 * and after posting. Money is summed in kopecks by the purchase price of the variant, else of its card.
 */
final class StocktakeReport
{
    public const TAB_DIFFERENCE = 'difference';

    public const TAB_MATCH = 'match';

    public const TAB_UNCOUNTED = 'uncounted';

    public const TAB_ISSUES = 'issues';

    public const TABS = [self::TAB_DIFFERENCE, self::TAB_MATCH, self::TAB_UNCOUNTED, self::TAB_ISSUES];

    public const CHUNK = 500;

    /**
     * Lines posting never writes: the file had an unreadable fact for them (IV-07), or nobody has counted them and
     * something is wrong with their rows, so «Считать нулём» must not guess.
     *
     * @param  Builder<StocktakeItem>  $query
     */
    public static function whereNotBlocked(Builder $query): void
    {
        $query->where(fn (Builder $issue) => $issue->whereNull('issue')
            ->orWhere(fn (Builder $warning) => $warning->where('issue', '!=', StocktakeFileReader::ISSUE_BAD_QTY)->whereNotNull('counted_qty')));
    }

    /**
     * Lines of units that are still in the catalogue: posting never writes a unit deleted since the snapshot (a variant
     * removed, a soft-deleted card or variant), so it stays out of the totals. A difference already applied counts even
     * if the unit was deleted afterwards, so a posted report reads as it was posted.
     *
     * @param  Builder<StocktakeItem>  $query
     */
    private function whereNotGone(Builder $query, Stocktake $stocktake): void
    {
        $postedAt = $stocktake->status === StocktakeStatus::Posted ? $stocktake->posted_at : null;
        $deleted = function (string $table, string $column) use ($postedAt): Closure {
            return fn (QueryBuilder $sub) => $sub->from($table)->whereColumn($table.'.id', 'stocktake_items.'.$column)
                ->whereNotNull($table.'.deleted_at')
                ->when($postedAt !== null, fn (QueryBuilder $before) => $before->where($table.'.deleted_at', '<=', $postedAt));
        };

        $query->where(fn (Builder $line) => $line
            ->where(fn (Builder $applied) => $applied->whereNotNull('stocktake_items.posted_delta')->where('stocktake_items.posted_delta', '!=', 0))
            ->orWhere(fn (Builder $alive) => $alive
                ->whereNotNull('stocktake_items.product_id')
                ->where(fn (Builder $unit) => $unit->whereNotNull('stocktake_items.variant_id')->orWhereNull('stocktake_items.variant_label'))
                ->whereNotExists($deleted('products', 'product_id'))
                ->whereNotExists($deleted('product_variants', 'variant_id'))));
    }

    /**
     * The same rule for a line of {@see withCost()}, without a query.
     */
    public function isGone(Stocktake $stocktake, StocktakeItem $item): bool
    {
        if ($item->book_qty === null || ($item->posted_delta !== null && $item->posted_delta !== 0)) {
            return false;
        }

        if ($item->product_id === null || ($item->variant_id === null && $item->variant_label !== null)) {
            return true;
        }

        $postedAt = $stocktake->status === StocktakeStatus::Posted ? $stocktake->posted_at?->format('Y-m-d H:i:s') : null;

        foreach (['product_deleted_at', 'variant_deleted_at'] as $column) {
            $deletedAt = $item->getAttribute($column);

            if (is_string($deletedAt) && ($postedAt === null || $deletedAt <= $postedAt)) {
                return true;
            }
        }

        return false;
    }

    private function isBlocked(StocktakeItem $item): bool
    {
        return $item->issue === StocktakeFileReader::ISSUE_BAD_QTY || ($item->issue !== null && $item->counted_qty === null);
    }

    /**
     * @return Builder<StocktakeItem>
     */
    public function query(Stocktake $stocktake, string $tab): Builder
    {
        $query = StocktakeItem::query()->where('stocktake_items.stocktake_id', $stocktake->id);

        return match ($tab) {
            self::TAB_ISSUES => $query->whereNotNull('issue')->where('issue', '!=', StocktakeFileReader::SEEN),
            self::TAB_UNCOUNTED => $query->whereNotNull('book_qty')->whereNull('counted_qty'),
            self::TAB_MATCH => $query->whereNotNull('book_qty')->whereNotNull('counted_qty')->whereRaw('counted_qty = book_qty + in_orders_qty'),
            default => $query->whereNotNull('book_qty')->tap(self::whereNotBlocked(...))->where(function (Builder $where) use ($stocktake): void {
                $where->where(fn (Builder $counted) => $counted->whereNotNull('counted_qty')->whereRaw('counted_qty <> book_qty + in_orders_qty'));

                if ($stocktake->uncounted === StocktakeUncounted::Zero) {
                    $where->orWhere(fn (Builder $uncounted) => $uncounted->whereNull('counted_qty')->whereRaw('book_qty + in_orders_qty <> 0'));
                }
            }),
        };
    }

    /** Expected on the shelf; null for a problem row of the file. */
    public function expected(StocktakeItem $item): ?int
    {
        return $item->book_qty === null ? null : $item->book_qty + $item->in_orders_qty;
    }

    /** Counted minus expected, null while there is nothing to compare. */
    public function difference(Stocktake $stocktake, StocktakeItem $item): ?int
    {
        $expected = $this->expected($item);
        $counted = $item->counted_qty ?? ($stocktake->uncounted === StocktakeUncounted::Zero ? 0 : null);

        return $expected === null || $counted === null || $this->isBlocked($item) ? null : $counted - $expected;
    }

    /**
     * Adds `unit_cost` to the lines (the purchase price of the variant, else of its card) and when the card or the
     * variant was deleted, for {@see isGone()}.
     *
     * @param  Builder<StocktakeItem>  $query
     * @return Builder<StocktakeItem>
     */
    public function withCost(Builder $query): Builder
    {
        return $query->select('stocktake_items.*')->selectRaw(
            'coalesce((select cost_price from product_variants where product_variants.id = stocktake_items.variant_id), '
            .'(select cost_price from products where products.id = stocktake_items.product_id)) as unit_cost, '
            .'(select deleted_at from products where products.id = stocktake_items.product_id) as product_deleted_at, '
            .'(select deleted_at from product_variants where product_variants.id = stocktake_items.variant_id) as variant_deleted_at',
        );
    }

    /** The purchase price of the unit in kopecks; null when unknown. Needs a line of {@see withCost()}. */
    public function cost(StocktakeItem $item): ?int
    {
        return $this->kopecks($item->getAttribute('unit_cost'));
    }

    private function kopecks(mixed $price): ?int
    {
        if ($price === null) {
            return null;
        }

        // SQLite returns decimals as numbers: two decimals make them exact again.
        return Money::fromRubles(is_string($price) ? $price : number_format((float) $price, 2, '.', ''));
    }

    /**
     * IV-08 «движение после снимка»: the sum of stock changes of each unit since its journal mark, without the rows of
     * this stocktake itself. One query for the whole page.
     *
     * @param  list<int>  $itemIds
     * @return array<int, int> by item id
     */
    public function movementsAfter(Stocktake $stocktake, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return DB::table('stocktake_items as i')
            ->join('stock_movements as m', function ($join): void {
                $join->on('m.product_id', '=', 'i.product_id')
                    ->on('m.id', '>', 'i.journal_mark')
                    ->where(function ($unit): void {
                        // A row of a removed variant has no variant id either: `is_variant_row` keeps it off the card.
                        $unit->whereColumn('m.variant_id', 'i.variant_id')
                            ->orWhere(fn ($own) => $own->where('m.is_variant_row', false)->whereNull('i.variant_id')->whereNull('i.variant_label'));
                    });
            })
            ->whereIn('i.id', $itemIds)
            ->where(function ($query) use ($stocktake): void {
                $query->whereNull('m.source_type')
                    ->orWhere('m.source_type', '!=', StockDocumentType::Stocktake->value)
                    ->orWhere('m.source_id', '!=', $stocktake->id);
            })
            ->groupBy('i.id')
            ->selectRaw('i.id as item_id, sum(m.stock_delta) as delta')
            ->pluck('delta', 'item_id')
            ->map(fn (mixed $delta): int => (int) $delta)
            ->all();
    }

    /**
     * IV-05: the lines whose quantity in unshipped orders is no longer what the snapshot saw. A shipment writes no
     * journal row, so only this shows that the expected quantity is out of date. One query with one GROUP BY; limit it
     * to the units of a page with $productIds.
     *
     * @param  list<int>|null  $productIds
     * @return Builder<StocktakeItem>
     */
    public function ordersChanged(Stocktake $stocktake, ?array $productIds = null): Builder
    {
        $query = StocktakeItem::query()
            ->where('stocktake_items.stocktake_id', $stocktake->id)
            ->whereNotNull('stocktake_items.book_qty')
            ->whereNotNull('stocktake_items.product_id')
            // Not a line of a removed variant.
            ->where(fn (Builder $unit) => $unit->whereNotNull('stocktake_items.variant_id')->orWhereNull('stocktake_items.variant_label'));

        // Orders left out of the expected quantity cannot make it stale; a posted document is history.
        if (! $stocktake->include_open_orders || $stocktake->status === StocktakeStatus::Posted) {
            return $query->whereRaw('1 = 0');
        }

        $now = StocktakeSnapshot::openOrderItems()
            ->whereIn('order_items.product_id', $productIds ?? DB::table('stocktake_items')->select('product_id')->where('stocktake_id', $stocktake->id)->whereNotNull('product_id'))
            ->groupBy('order_items.product_id', 'order_items.variant_id')
            ->selectRaw('order_items.product_id, order_items.variant_id, sum(order_items.stock_applied_qty) as qty');

        return $query
            ->leftJoinSub($now, 'open_now', function (JoinClause $join): void {
                $join->on('open_now.product_id', '=', 'stocktake_items.product_id')
                    ->where(function (JoinClause $unit): void {
                        $unit->whereColumn('open_now.variant_id', 'stocktake_items.variant_id')
                            ->orWhere(fn ($own) => $own->whereNull('open_now.variant_id')->whereNull('stocktake_items.variant_id'));
                    });
            })
            ->whereRaw('coalesce(open_now.qty, 0) <> stocktake_items.in_orders_qty')
            ->select('stocktake_items.*');
    }

    /**
     * Which of the given lines (a page) have changed in orders.
     *
     * @param  iterable<StocktakeItem>  $items
     * @return array<int, true> by item id
     */
    public function ordersChangedOf(Stocktake $stocktake, iterable $items): array
    {
        $items = collect($items);

        if ($items->isEmpty()) {
            return [];
        }

        $ids = $this->ordersChanged($stocktake, $items->pluck('product_id')->filter()->unique()->values()->all())
            ->whereIn('stocktake_items.id', $items->pluck('id')->all())
            ->pluck('stocktake_items.id');

        return array_fill_keys($ids->all(), true);
    }

    /**
     * Changed lines that posting would write: counted, or uncounted counted as zero.
     */
    public function ordersChangedToPost(Stocktake $stocktake): int
    {
        return $this->ordersChanged($stocktake)
            ->tap(self::whereNotBlocked(...))
            ->when($stocktake->uncounted !== StocktakeUncounted::Zero, fn (Builder $query) => $query->whereNotNull('stocktake_items.counted_qty'))
            ->count('stocktake_items.id');
    }

    /**
     * IV-08 totals of the differences.
     *
     * @return array{surplus_positions: int, surplus_units: int, surplus_sum: int, shortage_positions: int, shortage_units: int, shortage_sum: int, without_cost: int, without_cost_percent: int, uncounted: int, problem: int, uncounted_gone: int}
     */
    public function totals(Stocktake $stocktake): array
    {
        $totals = ['surplus_positions' => 0, 'surplus_units' => 0, 'surplus_sum' => 0, 'shortage_positions' => 0, 'shortage_units' => 0, 'shortage_sum' => 0, 'without_cost' => 0];

        $this->query($stocktake, self::TAB_DIFFERENCE)
            ->tap(fn (Builder $query) => $this->whereNotGone($query, $stocktake))
            ->leftJoin('product_variants as v', 'v.id', '=', 'stocktake_items.variant_id')
            ->leftJoin('products as p', 'p.id', '=', 'stocktake_items.product_id')
            ->select(['stocktake_items.id', 'book_qty', 'in_orders_qty', 'counted_qty', DB::raw('coalesce(v.cost_price, p.cost_price) as unit_cost')])
            ->toBase()
            ->chunkById(2000, function ($rows) use (&$totals): void {
                foreach ($rows as $row) {
                    $difference = (int) $row->counted_qty - (int) $row->book_qty - (int) $row->in_orders_qty;
                    $side = $difference > 0 ? 'surplus' : 'shortage';
                    $totals[$side.'_positions']++;
                    $totals[$side.'_units'] += abs($difference);

                    if ($row->unit_cost === null) {
                        $totals['without_cost']++;
                    } else {
                        $totals[$side.'_sum'] += abs($difference) * (int) $this->kopecks($row->unit_cost);
                    }
                }
            }, 'stocktake_items.id', 'id');

        $positions = $totals['surplus_positions'] + $totals['shortage_positions'];
        $totals['without_cost_percent'] = $positions === 0 ? 0 : intdiv($totals['without_cost'] * 100 + intdiv($positions, 2), $positions);
        // One query: uncounted lines, and lines that will not be posted because of the file (see whereNotBlocked()).
        $counts = StocktakeItem::query()->where('stocktake_items.stocktake_id', $stocktake->id)->whereNotNull('book_qty')
            ->tap(fn (Builder $query) => $this->whereNotGone($query, $stocktake))
            ->toBase()
            ->selectRaw(
                'coalesce(sum(case when counted_qty is null and issue is null then 1 else 0 end), 0) as uncounted, '
                .'coalesce(sum(case when issue is not null and (issue = ? or counted_qty is null) then 1 else 0 end), 0) as problem',
                [StocktakeFileReader::ISSUE_BAD_QTY],
            )->first();
        $totals['uncounted'] = (int) ($counts->uncounted ?? 0);
        $totals['problem'] = (int) ($counts->problem ?? 0);
        // The «Не посчитано» tab lists these too, marked; with them its rows are accounted for.
        $totals['uncounted_gone'] = $this->query($stocktake, self::TAB_UNCOUNTED)
            ->whereNot(fn (Builder $query) => $this->whereNotGone($query, $stocktake))
            ->count();

        return $totals;
    }

    /**
     * IV-09 «Резерв больше остатка»: posted units now holding more reservations than stock.
     *
     * @return list<array{sku: string, name: string, variant_label: string|null, stock: int, reserved: int}>
     */
    public function overReserved(Stocktake $stocktake, int $limit = 100): array
    {
        $rows = [];

        foreach (['product_variants' => 'variant_id', 'products' => 'product_id'] as $table => $column) {
            $found = DB::table('stocktake_items as i')
                ->join($table.' as u', 'u.id', '=', 'i.'.$column)
                ->where('i.stocktake_id', $stocktake->id)
                ->whereNotNull('i.posted_at')
                ->when($column === 'product_id', fn ($query) => $query->whereNull('i.variant_id')->whereNull('i.variant_label'))
                ->whereColumn('u.reserved_qty', '>', 'u.stock_qty')
                ->orderBy('i.id')
                ->limit($limit)
                ->get(['i.sku', 'i.name', 'i.variant_label', 'u.stock_qty', 'u.reserved_qty']);

            foreach ($found as $row) {
                $rows[] = ['sku' => $row->sku, 'name' => $row->name, 'variant_label' => $row->variant_label, 'stock' => (int) $row->stock_qty, 'reserved' => (int) $row->reserved_qty];
            }
        }

        return array_slice($rows, 0, $limit);
    }
}
