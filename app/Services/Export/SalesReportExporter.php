<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Enums\ReportDimension;
use App\Services\Pricing\ContractPrices;
use App\Services\Reports\ReportFormat;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportQuery;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;

/**
 * RP-14: the sales report as an .xlsx file, built from the daily aggregates only: sums, quantities and names of
 * products, groups, codes, channels and staff; no customer data (NF-85). Cost and margin columns exist only when the
 * export was requested with `reports.margin`.
 *
 * @phpstan-import-type Metrics from SalesReportQuery
 *
 * @phpstan-type Params array{from?: string, to?: string, granularity?: string, compare?: bool, margin?: bool}
 */
final class SalesReportExporter
{
    public function __construct(private readonly SalesReportQuery $report) {}

    /**
     * Product rows of the file: what decides between building at once and in the queue.
     *
     * @param  array<string, mixed>  $params
     */
    public function count(array $params): int
    {
        $period = $this->period($params);

        return DB::query()->fromSub(
            DB::table('report_daily_products')->whereBetween('day', [$period->first(), $period->last()])->where('qty', '>', 0)
                ->select('product_id', 'variant_id')->groupBy('product_id', 'variant_id'),
            'grouped',
        )->count();
    }

    /**
     * Write the file and return the number of product rows.
     *
     * @param  array<string, mixed>  $params
     */
    public function export(array $params, string $path): int
    {
        $period = $this->period($params);
        $granularity = $period->granularity(isset($params['granularity']) ? (string) $params['granularity'] : null);
        $margin = ($params['margin'] ?? false) === true;
        $compare = ($params['compare'] ?? false) === true;
        $totals = $this->report->totals($period);
        $book = new XlsxBook($path);

        try {
            $this->dynamics($book, $period, $granularity, $compare, $margin, $totals['certificate'] > 0, $totals['points'] > 0);
            $rows = $this->products($book, $period, $totals['goods'], $margin);
            $this->categories($book, $period, $totals['goods'], $margin);

            $this->breakdown($book, 'channels', $this->report->rows(ReportDimension::Channel, $period), $totals['revenue'], $margin);
            $sources = $this->report->rows(ReportDimension::Source, $period);
            $this->breakdown($book, 'sources', $sources, $totals['revenue'], $margin);
            $this->campaigns($book, $period, $sources, $totals['revenue'], $margin);
            $this->breakdown($book, 'groups', $this->report->rows(ReportDimension::Group, $period), $totals['revenue'], $margin);
            $this->breakdown($book, 'promo', $this->report->rows(ReportDimension::Promo, $period), $totals['revenue'], $margin, discount: true);
            $this->breakdown($book, 'managers', $this->report->rows(ReportDimension::Manager, $period), $totals['revenue'], $margin);
            $this->breakdown($book, 'customers', $this->report->rows(ReportDimension::CustomerKind, $period), $totals['revenue'], $margin);

            if (app(OrderDeskSettings::class)->payments_enabled) {
                $this->breakdown($book, 'payments', $this->report->rows(ReportDimension::Payment, $period), $totals['revenue'], $margin);
            }

            if (app(ContractPrices::class)->enabled()) {
                $this->breakdown($book, 'price_sources', $this->report->rows(ReportDimension::PriceSource, $period), $totals['revenue'], $margin);
            }

            if ($this->returnsUsed()) {
                $this->returns($book, $period, $margin);
            }
        } finally {
            $book->close();
        }

        return $rows;
    }

    private function dynamics(XlsxBook $book, ReportPeriod $period, string $granularity, bool $compare, bool $margin, bool $certificates, bool $points): void
    {
        $book->sheet(__('reports.export.sheets.dynamics'), [1 => 16]);
        $header = [__('reports.columns.period'), ...$this->metricHeader(['orders', 'revenue', 'goods', 'delivery', 'discount', 'qty', 'average'])];

        if ($margin) {
            $header = [...$header, ...$this->metricHeader(['cost', 'margin', 'margin_percent'])];
        }

        if ($compare) {
            $header = [...$header, __('reports.export.previous_orders'), __('reports.export.previous_revenue')];
        }

        $returns = $this->returnsUsed();

        if ($returns) {
            $header = [...$header, ...$this->metricHeader(['returns', 'return_qty', 'return_amount', 'revenue_net', ...($margin ? ['margin_net'] : [])])];
        }

        $extra = [...($certificates ? ['certificate'] : []), ...($points ? ['points'] : [])];
        $book->header($extra === [] ? $header : [...$header, ...$this->metricHeader($extra)]);

        $series = $this->report->series($period, $granularity)[''] ?? [];
        // The previous period has the same number of days, so its buckets are matched by position.
        $previous = $compare ? array_values($this->report->series($period->previous(), $granularity)[''] ?? []) : [];
        $i = 0;

        foreach ($series as $bucket => $m) {
            $average = ReportFormat::average($m['revenue'], $m['orders']);
            $row = [
                ReportPeriod::bucketLabel((string) $bucket, $granularity), $m['orders'], $book->money($m['revenue']), $book->money($m['goods']),
                $book->money($m['delivery']), $book->money($m['discount']), $m['qty'], $book->money($average),
            ];

            if ($margin) {
                $row = [...$row, $book->money($m['cost']), $book->money($m['costed'] - $m['cost']), $book->percent($m['costed'] - $m['cost'], $m['costed'])];
            }

            if ($compare) {
                $row = [...$row, $previous[$i]['orders'] ?? null, $book->money($previous[$i]['revenue'] ?? null)];
            }

            if ($returns) {
                $row = [...$row, $m['returns'], $m['return_qty'], $book->money($m['return_goods'] + $m['return_delivery']),
                    $book->money($m['revenue'] - $m['return_goods'] - $m['return_delivery'])];

                if ($margin) {
                    $row[] = $book->money($m['costed'] - $m['cost'] - ($m['return_costed'] - $m['return_cost']));
                }
            }

            foreach ($extra as $metric) {
                $row[] = $book->money($m[$metric]);
            }

            $book->row($row);
            $i++;
        }
    }

    private function products(XlsxBook $book, ReportPeriod $period, int $goods, bool $margin): int
    {
        $book->sheet(__('reports.export.sheets.products'), [1 => 40, 2 => 30, 3 => 18]);
        $header = [__('reports.columns.product'), __('reports.columns.variant'), __('reports.columns.sku'), ...$this->metricHeader(['qty', 'orders', 'revenue']), __('reports.columns.share')];
        $book->header($margin ? [...$header, ...$this->metricHeader(['cost', 'margin', 'margin_percent'])] : $header);

        $rows = 0;

        foreach ($this->report->productChunks($period) as $chunk) {
            foreach ($chunk as $product) {
                $row = [$product['name'], $product['variant'], $product['sku'], $product['qty'], $product['orders'], $book->money($product['revenue']), $book->percent($product['revenue'], $goods)];

                if ($margin) {
                    $m = $product['costed'] - $product['cost'];
                    $row = [...$row, $book->money($product['cost']), $book->money($m), $book->percent($m, $product['costed'])];
                }

                $book->row($row);
                $rows++;
            }
        }

        return $rows;
    }

    private function categories(XlsxBook $book, ReportPeriod $period, int $goods, bool $margin): void
    {
        $book->sheet(__('reports.export.sheets.categories'), [1 => 40]);
        $header = [__('reports.columns.category'), ...$this->metricHeader(['revenue', 'qty']), __('reports.columns.share')];
        $book->header($margin ? [...$header, ...$this->metricHeader(['cost', 'margin', 'margin_percent'])] : $header);

        foreach ($this->report->categories($period) as $category) {
            $row = [str_repeat('— ', max(0, $category['depth'] - 1)).$category['name'], $book->money($category['revenue']), $category['qty'], $book->percent($category['revenue'], $goods)];

            if ($margin) {
                $m = $category['costed'] - $category['cost'];
                $row = [...$row, $book->money($category['cost']), $book->money($m), $book->percent($m, $category['costed'])];
            }

            $book->row($row);
        }
    }

    /** RT-16: the returns columns and sheet exist once a return was posted. */
    private function returnsUsed(): bool
    {
        return app(WarehouseSettings::class)->returns_used_at !== null;
    }

    /** RT-15: by reason, then the most returned products; margin columns only with `reports.margin`. */
    private function returns(XlsxBook $book, ReportPeriod $period, bool $margin): void
    {
        $book->sheet(__('reports.export.sheets.returns'), [1 => 40, 2 => 30, 3 => 18]);
        $rows = $this->report->rows(ReportDimension::ReturnReason, $period);
        $total = array_sum(array_map(fn (array $row): int => $row['metrics']['return_goods'] + $row['metrics']['return_delivery'], $rows));
        $header = [__('reports.returns.reason'), __('reports.metrics.returns'), __('reports.metrics.return_qty'), __('reports.returns.restocked'),
            __('reports.returns.written_off'), __('reports.metrics.return_amount'), __('reports.columns.share')];
        $book->header($margin ? [...$header, __('reports.returns.cost_back')] : $header);

        foreach ($rows as $item) {
            $m = $item['metrics'];
            $amount = $m['return_goods'] + $m['return_delivery'];
            $row = [$item['label'], $m['returns'], $m['return_qty'], $m['restock_qty'], $m['return_qty'] - $m['restock_qty'], $book->money($amount), $book->percent($amount, $total)];

            if ($margin) {
                $row[] = $book->money($m['return_cost']);
            }

            $book->row($row);
        }

        $book->row([]);
        $book->header([__('reports.columns.product'), __('reports.columns.variant'), __('reports.columns.sku'), __('reports.metrics.return_qty'),
            __('reports.returns.sold'), __('reports.returns.rate'), __('reports.metrics.return_amount')]);

        foreach ($this->report->returnedProducts($period) as $product) {
            $book->row([$product['name'], $product['variant'], $product['sku'], $product['returned'], $product['sold'],
                $product['sold'] > 0 && ! $product['bundle'] ? $book->percent($product['returned'], $product['sold']) : '—', $book->money($product['amount'])]);
        }
    }

    /**
     * @param  list<array{key: string, label: string, metrics: Metrics}>  $rows
     */
    private function breakdown(XlsxBook $book, string $sheet, array $rows, int $revenue, bool $margin, bool $discount = false): void
    {
        $book->sheet(__('reports.export.sheets.'.$sheet), [1 => 36]);
        $header = [__('reports.columns.value'), ...$this->metricHeader(['orders', 'revenue', 'average']), __('reports.columns.share')];

        if ($discount) {
            $header[] = __('reports.metrics.discount');
        }

        $book->header($margin ? [...$header, ...$this->metricHeader(['cost', 'margin'])] : $header);

        foreach ($rows as $item) {
            $book->row($this->breakdownRow($book, [$item['label']], $item['metrics'], $revenue, $margin, $discount));
        }
    }

    /**
     * @param  list<array{key: string, label: string, metrics: Metrics}>  $sources
     */
    private function campaigns(XlsxBook $book, ReportPeriod $period, array $sources, int $revenue, bool $margin): void
    {
        $labels = [];

        foreach ($sources as $source) {
            $labels[$source['key']] = $source['label'];
        }

        $book->sheet(__('reports.export.sheets.campaigns'), [1 => 36, 2 => 36]);
        $header = [__('reports.columns.value'), __('reports.tabs.sources'), ...$this->metricHeader(['orders', 'revenue', 'average']), __('reports.columns.share')];
        $book->header($margin ? [...$header, ...$this->metricHeader(['cost', 'margin'])] : $header);

        foreach ($this->report->rows(ReportDimension::Campaign, $period) as $item) {
            $source = $item['key'] === '' ? '' : ($labels[SalesReportQuery::sourceOfCampaign($item['key'])] ?? '');
            $book->row($this->breakdownRow($book, [$item['label'], $source], $item['metrics'], $revenue, $margin, false));
        }
    }

    /**
     * @param  list<string>  $first
     * @param  Metrics  $m
     * @return list<string|int|Cell>
     */
    private function breakdownRow(XlsxBook $book, array $first, array $m, int $revenue, bool $margin, bool $discount): array
    {
        $average = ReportFormat::average($m['revenue'], $m['orders']);
        $row = [...$first, $m['orders'], $book->money($m['revenue']), $book->money($average), $book->percent($m['revenue'], $revenue)];

        if ($discount) {
            $row[] = $book->money($m['discount']);
        }

        if ($margin) {
            $row = [...$row, $book->money($m['cost']), $book->money($m['costed'] - $m['cost'])];
        }

        return $row;
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function metricHeader(array $keys): array
    {
        return array_map(fn (string $key): string => __('reports.metrics.'.$key), $keys);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function period(array $params): ReportPeriod
    {
        return ReportPeriod::make('custom', isset($params['from']) ? (string) $params['from'] : null, isset($params['to']) ? (string) $params['to'] : null);
    }
}
