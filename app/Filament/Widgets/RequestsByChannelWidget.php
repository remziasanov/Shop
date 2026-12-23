<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\OrderChannel;
use App\Services\Dashboard\DashboardStats;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * TM-14: «Обращения по каналам за 30 дней»: the number and the sum of the requests that came from the site, the
 * installed app and the Telegram Mini App.
 */
class RequestsByChannelWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return app(PermissionService::class)->allowsCurrent('orders.view');
    }

    protected function getHeading(): ?string
    {
        return __('dashboard.channels.heading');
    }

    protected function getColumns(): int
    {
        return app(OrderDeskSettings::class)->manual_order_enabled ? 4 : 3;
    }

    protected function getStats(): array
    {
        $channels = app(DashboardStats::class)->requestsByChannel();
        $stats = [];

        $withManual = app(OrderDeskSettings::class)->manual_order_enabled;

        foreach (OrderChannel::cases() as $channel) {
            // A cache entry written before an update may lack a newer channel.
            $row = $channels[$channel->value] ?? ['count' => 0, 'sum' => 0];

            // NF-81: «Вручную» appears once the feature is on, or while such orders are still within the period.
            if ($channel === OrderChannel::Manual && ! $withManual && $row['count'] === 0) {
                continue;
            }
            $stats[] = Stat::make($channel->label(), $row['count'])
                ->description(__('dashboard.channels.sum', ['sum' => Money::format($row['sum'])]));
        }

        return $stats;
    }
}
