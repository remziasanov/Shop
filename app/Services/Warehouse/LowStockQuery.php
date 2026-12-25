<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Services\Bundles\BundleFeatures;
use App\Settings\SalesSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * LS-03: the watched units in SQL, without a subquery per row. A unit is watched when its product is on and not
 * deleted, a variant is active, its stock is tracked and the effective threshold is above zero. «Low»: available
 * between 1 and the threshold; «out»: available at most 0.
 */
final class LowStockQuery
{
    public function __construct(private readonly SalesSettings $sales) {}

    /**
     * One row per watched unit: product_id, variant_id (null), sku, name, available, threshold.
     *
     * @param  list<int>|null  $productIds  only these cards
     */
    public function units(?array $productIds = null): Builder
    {
        $global = (int) $this->sales->low_stock_threshold;

        $products = DB::table('products as p')
            ->where('p.has_variants', false)->where('p.is_active', true)->whereNull('p.deleted_at')->whereNotNull('p.stock_qty')
            ->whereRaw('coalesce(p.low_stock_threshold, ?) > 0', [$global])
            ->when($productIds !== null, fn (Builder $query) => $query->whereIn('p.id', (array) $productIds))
            ->selectRaw('p.id as product_id, null as variant_id, p.sku as sku, p.name as name, p.stock_qty - p.reserved_qty as available, coalesce(p.low_stock_threshold, ?) as threshold', [$global])
            ->tap(fn ($query) => app(BundleFeatures::class)->excludeBundles($query, 'p.kind'));

        $variants = DB::table('product_variants as v')
            ->join('products as c', 'c.id', '=', 'v.product_id')
            ->where('c.has_variants', true)->where('c.is_active', true)->whereNull('c.deleted_at')
            ->where('v.is_active', true)->whereNull('v.deleted_at')->whereNotNull('v.stock_qty')
            ->whereRaw('coalesce(v.low_stock_threshold, c.low_stock_threshold, ?) > 0', [$global])
            ->when($productIds !== null, fn (Builder $query) => $query->whereIn('c.id', (array) $productIds))
            ->selectRaw('c.id as product_id, v.id as variant_id, v.sku as sku, c.name as name, v.stock_qty - v.reserved_qty as available, coalesce(v.low_stock_threshold, c.low_stock_threshold, ?) as threshold', [$global]);

        return DB::query()->fromSub($products->unionAll($variants), 'units');
    }

    /**
     * How many units are low and how many are out, one query.
     *
     * @return array{low: int, out: int}
     */
    public function counts(): array
    {
        $row = $this->units()
            ->selectRaw('sum(case when available > 0 and available <= threshold then 1 else 0 end) as low, sum(case when available <= 0 then 1 else 0 end) as gone')
            ->first();

        return ['low' => (int) ($row->low ?? 0), 'out' => (int) ($row->gone ?? 0)];
    }
}
