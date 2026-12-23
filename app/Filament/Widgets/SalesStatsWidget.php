<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Pages\SalesReports;
use App\Services\Dashboard\DashboardStats;
use App\Services\Reports\ReportFormat;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * RP-15: «Продажи» on the dashboard, from the daily aggregates.
 */
class SalesStatsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 0;

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        $settings = app(OrderDeskSettings::class);

        return $settings->reports_enabled && $settings->reports_dashboard && app(PermissionService::class)->allowsCurrent('reports.view');
    }

    protected function getHeading(): ?string
    {
        return __('reports.dashboard.heading');
    }

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        $sales = app(DashboardStats::class)->sales();
        $url = SalesReports::getUrl();

        $orders = fn (int $count): string => __('reports.dashboard.orders', ['count' => $count]);

        return [
            Stat::make(__('reports.dashboard.today'), ReportFormat::money($sales['today']['revenue']))
                ->description($orders($sales['today']['orders']))
                ->url($url),
            Stat::make(__('reports.dashboard.week'), ReportFormat::money($sales['week']['revenue']))
                ->description($orders($sales['week']['orders']))
                ->url($url),
            Stat::make(__('reports.dashboard.average'), ReportFormat::money(ReportFormat::average($sales['month']['revenue'], $sales['month']['orders'])))
                ->description(__('reports.dashboard.all'))
                ->url($url),
        ];
    }
}
