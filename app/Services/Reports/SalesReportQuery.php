<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\OrderChannel;
use App\Enums\PaymentStatus;
use App\Enums\ProductKind;
use App\Enums\ReportDimension;
use App\Enums\ReturnReason;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleFeatures;
use App\Services\Catalog\CategoryTree;
use App\Services\Variants\VariantLabel;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * RP-09…RP-13: the read side of the sales reports. Reads the daily aggregates only, never `orders` or `order_items`
 * (NF-84); weeks and months are added up in PHP (MySQL 5.7: no window functions, no CTE). All money is in kopecks.
 *
 * @phpstan-type Metrics array{orders: int, qty: int, goods: int, discount: int, delivery: int, revenue: int, costed: int, cost: int,
 *     returns: int, return_qty: int, restock_qty: int, return_goods: int, return_delivery: int, return_costed: int, return_cost: int, certificate: int, points: int}
 * @phpstan-type Row array{key: string, label: string, metrics: Metrics}
 * @phpstan-type ProductRow array{product_id: int, variant_id: int, name: string, variant: string, sku: string, qty: int, orders: int, revenue: int, costed: int, cost: int}
 */
final class SalesReportQuery
{
    public const BREAKDOWN_LIMIT = 200;

    public const PRODUCT_LIMIT = 100;

    public const EXPORT_CHUNK = 1000;

    private const SEPARATOR = "\x1F";

    private const SUMS = 'sum(orders_count) as orders, sum(items_qty) as qty, sum(goods_total) as goods, sum(discount_total) as discount, '
        .'sum(delivery_total) as delivery, sum(revenue) as revenue, sum(costed_goods_total) as costed, sum(cost_total) as cost, '
        .'sum(returns_count) as returns, sum(returns_qty) as return_qty, sum(returns_restock_qty) as restock_qty, sum(returns_goods_total) as return_goods, '
        .'sum(returns_delivery_total) as return_delivery, sum(returns_costed_total) as return_costed, sum(returns_cost_total) as return_cost, '
        .'sum(certificate_total) as certificate, sum(points_total) as points';

    /**
     * @return Metrics
     */
    public function totals(ReportPeriod $period): array
    {
        return $this->metrics($this->sales(ReportDimension::Total, $period)->selectRaw(self::SUMS)->first());
    }

    /**
     * Values per bucket, buckets without sales included.
     *
     * @return array<string, array<string, Metrics>> dimension key => bucket => metrics
     */
    public function series(ReportPeriod $period, string $granularity, ReportDimension $dimension = ReportDimension::Total): array
    {
        $rows = $this->sales($dimension, $period)->selectRaw('day, dim_key, '.self::SUMS)->groupBy('day', 'dim_hash', 'dim_key')->get();
        $empty = array_fill_keys($period->buckets($granularity), $this->metrics(null));
        $series = $dimension === ReportDimension::Total ? ['' => $empty] : [];

        foreach ($rows as $row) {
            $key = (string) $row->dim_key;
            $bucket = ReportPeriod::bucketOf(substr((string) $row->day, 0, 10), $granularity);
            $series[$key] ??= $empty;
            $series[$key][$bucket] = $this->sum($series[$key][$bucket], $this->metrics($row));
        }

        return $series;
    }

    /**
     * All values of one cut over the period, labelled, biggest revenue first.
     *
     * @return list<Row>
     */
    public function rows(ReportDimension $dimension, ReportPeriod $period): array
    {
        $rows = $this->sales($dimension, $period)
            ->selectRaw('dim_key, max(label) as label, '.self::SUMS)
            ->groupBy('dim_hash', 'dim_key')
            ->get();

        // Groups and staff are renamed and deleted: their rows take the newest name, and those gone are one row. A deleted
        // staff member joins «not assigned»: days calculated after the deletion have no id left (orders.manager_id is
        // nulled), so a row of their own would hold only the older days.
        $table = match ($dimension) {
            ReportDimension::Group => 'customer_groups',
            ReportDimension::Manager => 'users',
            default => null,
        };
        $latest = [];
        $existing = [];

        if ($table !== null) {
            $latest = $this->latestLabels($dimension, $period);
            $ids = $rows->pluck('dim_key')->filter(fn (mixed $key): bool => ctype_digit((string) $key))->all();
            $existing = DB::table($table)->whereIn('id', $ids)->pluck('id')->mapWithKeys(fn (mixed $id): array => [(string) $id => true])->all();
        }

        $result = [];

        foreach ($rows as $row) {
            $key = (string) $row->dim_key;
            $label = $row->label === null ? null : (string) $row->label;

            if ($table !== null) {
                if ($key !== '' && ! isset($existing[$key])) {
                    $key = $dimension === ReportDimension::Manager ? '' : SalesReportBuilder::DELETED;
                }

                $label = $key === '' || $key === SalesReportBuilder::DELETED ? null : ($latest[$key] ?? $label);
            }

            $metrics = $this->metrics($row);

            if (isset($result[$key])) {
                $result[$key]['metrics'] = $this->sum($result[$key]['metrics'], $metrics);

                continue;
            }

            $result[$key] = ['key' => $key, 'label' => $this->label($dimension, $key, $label), 'metrics' => $metrics];
        }

        $result = array_values($result);

        usort($result, fn (array $a, array $b): int => [$b['metrics']['revenue'], $a['label']] <=> [$a['metrics']['revenue'], $b['label']]);

        return $result;
    }

    /**
     * The label of the latest day of each key that has one (a derived table: MySQL 5.7 has no window functions).
     *
     * @return array<string, string>
     */
    private function latestLabels(ReportDimension $dimension, ReportPeriod $period): array
    {
        $last = $this->sales($dimension, $period)->whereNotNull('label')->selectRaw('dim_hash, max(day) as day')->groupBy('dim_hash');

        $rows = DB::table('report_daily_sales as sales')
            ->joinSub($last, 'last', fn (JoinClause $join) => $join->on('sales.dim_hash', '=', 'last.dim_hash')->on('sales.day', '=', 'last.day'))
            ->where('sales.dimension', $dimension->value)
            ->get(['sales.dim_key', 'sales.label']);

        $labels = [];

        foreach ($rows as $row) {
            $labels[(string) $row->dim_key] = (string) $row->label;
        }

        return $labels;
    }

    /**
     * RP-11: no more than 200 rows, the rest is folded into «Прочие».
     *
     * @param  list<Row>  $rows  already sorted
     * @return list<Row>
     */
    public function limit(array $rows): array
    {
        if (count($rows) <= self::BREAKDOWN_LIMIT) {
            return $rows;
        }

        $rest = $this->metrics(null);

        foreach (array_slice($rows, self::BREAKDOWN_LIMIT) as $row) {
            $rest = $this->sum($rest, $row['metrics']);
        }

        return [...array_slice($rows, 0, self::BREAKDOWN_LIMIT), ['key' => "\0rest", 'label' => __('reports.labels.other'), 'metrics' => $rest]];
    }

    /** The source key a campaign row belongs to; '' for the row «без кампании» and for campaigns without a source. */
    public static function sourceOfCampaign(string $campaignKey): string
    {
        $parts = explode(self::SEPARATOR, $campaignKey);
        $source = count($parts) === 3 ? $parts[0].self::SEPARATOR.$parts[1] : '';

        return $source === self::SEPARATOR ? '' : $source;
    }

    /**
     * Campaigns of the sources: source key => campaign rows.
     *
     * @return array<string, list<Row>>
     */
    public function campaignsBySource(ReportPeriod $period): array
    {
        $bySource = [];

        foreach ($this->rows(ReportDimension::Campaign, $period) as $row) {
            if ($row['key'] !== '') {
                $bySource[self::sourceOfCampaign($row['key'])][] = $row;
            }
        }

        return $bySource;
    }

    /**
     * @return array{source: string, medium: string}|null the UTM values of a source key, null for manual and unknown ones
     */
    public static function utm(string $key): ?array
    {
        $parts = explode(self::SEPARATOR, $key);

        return count($parts) === 2 && ! str_starts_with($key, SalesReportBuilder::MANUAL) ? ['source' => $parts[0], 'medium' => $parts[1]] : null;
    }

    /**
     * RP-10: products (or cards, when the variants are folded), best first. With several variants of a card folded,
     * an order that holds two of them counts once for each.
     *
     * @param  'qty'|'revenue'|'margin'  $sort
     * @param  list<int>|null  $categoryIds
     * @return list<ProductRow>
     */
    public function products(ReportPeriod $period, string $sort = 'revenue', bool $collapse = false, ?array $categoryIds = null, int $limit = self::PRODUCT_LIMIT): array
    {
        // «+ 0» keeps MySQL from walking a whole secondary index to get the groups in order: scanning and grouping in a
        // temporary table is several times faster on a year of rows (D-236). Valid on SQLite and MySQL 5.7 alike.
        $columns = $collapse ? ['product_id + 0'] : ['product_id + 0', 'variant_id + 0'];
        $select = $collapse ? 'product_id + 0 as product_id' : 'product_id + 0 as product_id, variant_id + 0 as variant_id';
        $order = match ($sort) {
            'qty' => 'sum(qty)',
            'margin' => 'sum(costed_goods_total) - sum(cost_total)',
            default => 'sum(goods_total)',
        };

        $query = $this->productSums($period, $select)
            ->groupByRaw(implode(', ', $columns))
            ->orderByRaw($order.' desc')
            ->orderByRaw(implode(', ', $columns))
            ->limit($limit);

        if ($categoryIds !== null) {
            $query->whereIn('category_id', $categoryIds);
        }

        return $this->describeProducts($query->get(), $collapse);
    }

    /**
     * RP-14: every product and variant of the period in batches, so that the export never holds all their names. One
     * grouped query, read row by row: a query per batch would scan the whole period each time. Only the raw sums of the
     * result stay in the buffer of the driver, a few megabytes for 20 000 keys.
     *
     * @return Generator<int, list<ProductRow>>
     */
    public function productChunks(ReportPeriod $period, int $size = self::EXPORT_CHUNK): Generator
    {
        // «+ 0» as in products(): a scan and a temporary table instead of a walk along a secondary index.
        $rows = $this->productSums($period, 'product_id + 0 as product_id, variant_id + 0 as variant_id')
            ->groupByRaw('product_id + 0, variant_id + 0')
            ->orderByRaw('product_id + 0, variant_id + 0')
            ->cursor();

        $batch = [];

        foreach ($rows as $row) {
            $batch[] = $row;

            if (count($batch) === $size) {
                yield $this->describeProducts(collect($batch), false);
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $this->describeProducts(collect($batch), false);
        }
    }

    /**
     * RT-15: the 100 products (variants) with the most returned units, with what was sold of them in the same period.
     *
     * @return list<array{product_id: int, variant_id: int, name: string, variant: string, sku: string, returned: int, sold: int, amount: int, bundle: bool}>
     */
    public function returnedProducts(ReportPeriod $period, int $limit = self::PRODUCT_LIMIT): array
    {
        $rows = DB::table('report_daily_products')
            ->whereBetween('day', [$period->first(), $period->last()])
            ->selectRaw('product_id + 0 as product_id, variant_id + 0 as variant_id, sum(returns_qty) as returned, sum(qty) as sold, sum(returns_goods_total) as amount')
            ->groupByRaw('product_id + 0, variant_id + 0')
            ->havingRaw('sum(returns_qty) > 0')
            ->orderByRaw('sum(returns_qty) desc, sum(returns_goods_total) desc, product_id + 0, variant_id + 0')
            ->limit($limit)
            ->get();
        $described = $this->describeProducts($rows, false);
        // BN-45: returns of a bundle are in pieces of its components, its sales in bundles.
        $bundles = app(BundleFeatures::class)->used() && $rows->isNotEmpty()
            ? Product::withTrashed()->whereIn('id', $rows->pluck('product_id')->all())->where('kind', ProductKind::Bundle->value)->pluck('id')->flip()
            : collect();
        $result = [];

        foreach ($rows as $index => $row) {
            $bundle = $bundles->has((int) $row->product_id);
            $result[] = [
                'product_id' => $described[$index]['product_id'],
                'variant_id' => $described[$index]['variant_id'],
                'bundle' => $bundle,
                'name' => $bundle ? __('reports.returns.in_bundles', ['name' => $described[$index]['name']]) : $described[$index]['name'],
                'variant' => $described[$index]['variant'],
                'sku' => $described[$index]['sku'],
                'returned' => (int) $row->returned,
                'sold' => (int) $row->sold,
                'amount' => $this->money($row->amount),
            ];
        }

        return $result;
    }

    private function productSums(ReportPeriod $period, string $select): Builder
    {
        return DB::table('report_daily_products')
            ->whereBetween('day', [$period->first(), $period->last()])
            // A row with returns only (RT-14) is no sale.
            ->where('qty', '>', 0)
            ->selectRaw($select.', sum(qty) as qty, sum(orders_count) as orders, sum(goods_total) as revenue, '
                .'sum(costed_goods_total) as costed, sum(cost_total) as cost');
    }

    /**
     * Adds names, variant labels and articles to grouped rows.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return list<ProductRow>
     */
    private function describeProducts(Collection $rows, bool $collapse): array
    {
        $names = [];
        $variants = [];
        $labels = [];

        foreach ($rows->pluck('product_id')->filter()->unique()->chunk(self::EXPORT_CHUNK) as $ids) {
            foreach (Product::withTrashed()->whereIn('id', $ids->all())->toBase()->get(['id', 'name', 'sku']) as $product) {
                $names[(int) $product->id] = [(string) $product->name, (string) $product->sku];
            }
        }

        if (! $collapse) {
            foreach ($rows->pluck('variant_id')->filter()->unique()->chunk(self::EXPORT_CHUNK) as $ids) {
                $found = ProductVariant::withTrashed()->whereIn('id', $ids->all())->get(['id', 'product_id', 'sku']);
                $labels += app(VariantLabel::class)->forMany($found);

                foreach ($found as $variant) {
                    $variants[$variant->id] = (string) $variant->sku;
                }
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $product = (int) $row->product_id;
            $variant = $collapse ? 0 : (int) $row->variant_id;

            $result[] = [
                'product_id' => $product,
                'variant_id' => $variant,
                'name' => $names[$product][0] ?? __('reports.labels.deleted_products'),
                'variant' => $labels[$variant] ?? '',
                'sku' => $variants[$variant] ?? ($names[$product][1] ?? ''),
                'qty' => (int) ($row->qty ?? 0),
                'orders' => (int) ($row->orders ?? 0),
                'revenue' => $this->money($row->revenue ?? null),
                'costed' => $this->money($row->costed ?? null),
                'cost' => $this->money($row->cost ?? null),
            ];
        }

        return $result;
    }

    /**
     * RP-10: category figures, each category including its descendants (rolled up in PHP over the tree).
     *
     * @return list<array{id: int, parent_id: int|null, depth: int, name: string, qty: int, revenue: int, costed: int, cost: int}> tree order
     */
    public function categories(ReportPeriod $period): array
    {
        $rows = DB::table('report_daily_products')
            ->whereBetween('day', [$period->first(), $period->last()])
            ->where('qty', '>', 0)
            ->selectRaw('category_id + 0 as category_id, sum(qty) as qty, sum(goods_total) as revenue, sum(costed_goods_total) as costed, sum(cost_total) as cost')
            ->groupByRaw('category_id + 0')
            ->get();

        $nodes = app(CategoryTree::class)->nodes();
        $sums = [];

        foreach ($rows as $row) {
            $id = isset($nodes[(int) $row->category_id]) ? (int) $row->category_id : 0;
            $values = ['qty' => (int) $row->qty, 'revenue' => $this->money($row->revenue), 'costed' => $this->money($row->costed), 'cost' => $this->money($row->cost)];

            for ($current = $id; ; $current = (int) $nodes[$current]->parentId) {
                $sums[$current] ??= ['qty' => 0, 'revenue' => 0, 'costed' => 0, 'cost' => 0];

                foreach ($values as $key => $value) {
                    $sums[$current][$key] += $value;
                }

                if ($current === 0 || $nodes[$current]->parentId === null || ! isset($nodes[$nodes[$current]->parentId])) {
                    break;
                }
            }
        }

        $result = [];
        $walk = function (array $children) use (&$walk, &$result, $sums): void {
            usort($children, fn ($a, $b): int => ($sums[$b->id]['revenue'] ?? 0) <=> ($sums[$a->id]['revenue'] ?? 0));

            foreach ($children as $node) {
                if (! isset($sums[$node->id])) {
                    continue;
                }

                $result[] = ['id' => $node->id, 'parent_id' => $node->parentId, 'depth' => $node->depth, 'name' => $node->name] + $sums[$node->id];
                $walk($node->children);
            }
        };
        $walk(app(CategoryTree::class)->roots());

        if (isset($sums[0])) {
            $result[] = ['id' => 0, 'parent_id' => null, 'depth' => 0, 'name' => __('reports.labels.no_category')] + $sums[0];
        }

        return $result;
    }

    /**
     * RP-08: how the days of the period stand, and the progress of a full rebuild.
     *
     * @return array{computed_at: CarbonImmutable|null, incomplete: bool, total: int, pending: int}
     */
    public function state(ReportPeriod $period): array
    {
        $row = DB::table('report_days')
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when computed_at is null and dirty_at is not null then 1 else 0 end) as pending')
            ->selectRaw('sum(case when computed_at is null and day between ? and ? then 1 else 0 end) as incomplete', [$period->first(), $period->last()])
            ->selectRaw('min(case when day between ? and ? then computed_at end) as computed', [$period->first(), $period->last()])
            ->first();

        return [
            'computed_at' => $row === null || $row->computed === null ? null : CarbonImmutable::parse((string) $row->computed),
            'incomplete' => (int) ($row->incomplete ?? 0) > 0,
            'total' => (int) ($row->total ?? 0),
            'pending' => (int) ($row->pending ?? 0),
        ];
    }

    /**
     * RP-15: today, the last 7 days and the last 30 days in one query.
     *
     * @return array{today: array{orders: int, revenue: int}, week: array{orders: int, revenue: int}, month: array{orders: int, revenue: int}}
     */
    public function recent(): array
    {
        $today = ReportPeriod::make('today');
        $week = ReportPeriod::make('7d');
        $month = ReportPeriod::make('30d');

        $select = [];
        $bindings = [];

        foreach (['today' => $today, 'week' => $week, 'month' => $month] as $name => $period) {
            $select[] = "sum(case when day >= ? then orders_count else 0 end) as {$name}_orders, sum(case when day >= ? then revenue else 0 end) as {$name}_revenue";
            array_push($bindings, $period->first(), $period->first());
        }

        $row = $this->sales(ReportDimension::Total, $month)->selectRaw(implode(', ', $select), $bindings)->first();
        $result = [];

        foreach (['today', 'week', 'month'] as $name) {
            $result[$name] = ['orders' => (int) ($row->{$name.'_orders'} ?? 0), 'revenue' => $this->money($row->{$name.'_revenue'} ?? null)];
        }

        return $result;
    }

    public function label(ReportDimension $dimension, string $key, ?string $label): string
    {
        return match ($dimension) {
            ReportDimension::Channel => OrderChannel::tryFrom($key)?->label() ?? $key,
            ReportDimension::Payment => PaymentStatus::tryFrom($key)?->label() ?? $key,
            ReportDimension::CustomerKind => __('reports.labels.'.($key === 'repeat' ? 'repeat' : 'new')),
            ReportDimension::Source => match (true) {
                $key === '' => __('reports.labels.unknown_source'),
                str_starts_with($key, SalesReportBuilder::MANUAL) => __('reports.labels.manual_source', ['source' => $label ?? '—']),
                default => $label ?? $key,
            },
            ReportDimension::Campaign => $key === '' ? __('reports.labels.no_campaign') : ($label ?? $key),
            ReportDimension::Group => match ($key) {
                '' => __('reports.labels.guest'),
                SalesReportBuilder::DELETED => __('reports.labels.deleted_group'),
                default => $label ?? '#'.$key,
            },
            ReportDimension::Promo => $key === '' ? __('reports.labels.no_promo') : $key,
            ReportDimension::Manager => $key === '' ? __('reports.labels.no_manager') : ($label ?? '#'.$key),
            ReportDimension::Total => __('reports.labels.total'),
            ReportDimension::ReturnReason => ReturnReason::tryFrom($key)?->label() ?? $key,
            ReportDimension::PriceSource => __('b2b.order.contract', ['name' => $label ?? $key]),
        };
    }

    private function sales(ReportDimension $dimension, ReportPeriod $period): Builder
    {
        return DB::table('report_daily_sales')->where('dimension', $dimension->value)->whereBetween('day', [$period->first(), $period->last()]);
    }

    /**
     * @return Metrics
     */
    private function metrics(?object $row): array
    {
        return [
            'orders' => (int) ($row->orders ?? 0),
            'qty' => (int) ($row->qty ?? 0),
            'goods' => $this->money($row->goods ?? null),
            'discount' => $this->money($row->discount ?? null),
            'delivery' => $this->money($row->delivery ?? null),
            'revenue' => $this->money($row->revenue ?? null),
            'costed' => $this->money($row->costed ?? null),
            'cost' => $this->money($row->cost ?? null),
            'returns' => (int) ($row->returns ?? 0),
            'return_qty' => (int) ($row->return_qty ?? 0),
            'restock_qty' => (int) ($row->restock_qty ?? 0),
            'return_goods' => $this->money($row->return_goods ?? null),
            'return_delivery' => $this->money($row->return_delivery ?? null),
            'return_costed' => $this->money($row->return_costed ?? null),
            'return_cost' => $this->money($row->return_cost ?? null),
            'certificate' => $this->money($row->certificate ?? null),
            'points' => $this->money($row->points ?? null),
        ];
    }

    /**
     * @param  Metrics  $a
     * @param  Metrics  $b
     * @return Metrics
     */
    private function sum(array $a, array $b): array
    {
        return [
            'orders' => $a['orders'] + $b['orders'],
            'qty' => $a['qty'] + $b['qty'],
            'goods' => $a['goods'] + $b['goods'],
            'discount' => $a['discount'] + $b['discount'],
            'delivery' => $a['delivery'] + $b['delivery'],
            'revenue' => $a['revenue'] + $b['revenue'],
            'costed' => $a['costed'] + $b['costed'],
            'cost' => $a['cost'] + $b['cost'],
            'returns' => $a['returns'] + $b['returns'],
            'return_qty' => $a['return_qty'] + $b['return_qty'],
            'restock_qty' => $a['restock_qty'] + $b['restock_qty'],
            'return_goods' => $a['return_goods'] + $b['return_goods'],
            'return_delivery' => $a['return_delivery'] + $b['return_delivery'],
            'return_costed' => $a['return_costed'] + $b['return_costed'],
            'return_cost' => $a['return_cost'] + $b['return_cost'],
            'certificate' => $a['certificate'] + $b['certificate'],
            'points' => $a['points'] + $b['points'],
        ];
    }

    /** A database sum (a decimal string on MySQL, a number on SQLite) in kopecks. */
    private function money(mixed $value): int
    {
        return is_int($value) || is_float($value) || is_string($value) ? Money::fromRubles($value) : 0;
    }
}
