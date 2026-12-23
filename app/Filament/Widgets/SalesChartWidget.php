<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\ReportDimension;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportQuery;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Locked;

/**
 * RP-09: revenue and number of orders of the chosen period, on the «Обзор» tab of the reports (not on the dashboard).
 */
class SalesChartWidget extends ChartWidget
{
    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    #[Locked]
    public string $granularity = 'day';

    /** RP-13: the revenue of new and repeat buyers instead of revenue and orders («Покупатели»). */
    #[Locked]
    public bool $customers = false;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return app(OrderDeskSettings::class)->reports_enabled && app(PermissionService::class)->allowsCurrent('reports.view');
    }

    public function getHeading(): ?string
    {
        return __($this->customers ? 'reports.chart.customers' : 'reports.chart.heading');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        abort_unless(static::canView(), 403);

        $period = ReportPeriod::make('custom', $this->from, $this->to);
        $granularity = $period->granularity($this->granularity);
        $labels = array_map(fn (string $bucket): string => ReportPeriod::bucketLabel($bucket, $granularity), $period->buckets($granularity));

        if ($this->customers) {
            $series = app(SalesReportQuery::class)->series($period, $granularity, ReportDimension::CustomerKind);
            $datasets = [];

            foreach (['new' => '#3b82f6', 'repeat' => '#10b981'] as $kind => $color) {
                $datasets[] = [
                    'label' => __('reports.labels.'.$kind),
                    'data' => array_map(fn (string $bucket): string => Money::toRubles($series[$kind][$bucket]['revenue'] ?? 0), $period->buckets($granularity)),
                    'borderColor' => $color,
                    'tension' => 0.2,
                ];
            }

            return ['datasets' => $datasets, 'labels' => $labels];
        }

        $points = app(SalesReportQuery::class)->series($period, $granularity)[''] ?? [];

        return [
            'datasets' => [
                [
                    'label' => __('reports.metrics.revenue'),
                    // Strings of rubles: no float arithmetic on money.
                    'data' => array_values(array_map(fn (array $m): string => Money::toRubles($m['revenue']), $points)),
                    'yAxisID' => 'y',
                    'fill' => 'start',
                    'tension' => 0.2,
                ],
                [
                    'label' => __('reports.metrics.orders'),
                    'data' => array_column($points, 'orders'),
                    'yAxisID' => 'orders',
                    'borderColor' => '#f59e0b',
                    'tension' => 0.2,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getOptions(): array
    {
        if ($this->customers) {
            return ['scales' => ['y' => ['beginAtZero' => true]]];
        }

        return [
            'scales' => [
                'y' => ['beginAtZero' => true, 'position' => 'left'],
                'orders' => ['beginAtZero' => true, 'position' => 'right', 'grid' => ['drawOnChartArea' => false], 'ticks' => ['precision' => 0]],
            ],
        ];
    }
}
