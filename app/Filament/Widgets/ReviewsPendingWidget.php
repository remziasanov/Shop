<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Reviews\ReviewResource;
use App\Services\Users\PermissionService;
use App\Settings\ReviewSettings;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * RV-12: reviews waiting for a decision, while reviews are on and for those who see them.
 */
class ReviewsPendingWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return app(ReviewSettings::class)->enabled && app(PermissionService::class)->allowsCurrent('reviews.view');
    }

    protected function getColumns(): int
    {
        return 1;
    }

    protected function getStats(): array
    {
        $count = ReviewResource::pendingCount();

        return [
            Stat::make(__('reviews.admin.widget.title'), $count)
                ->description(__('reviews.admin.widget.hint'))
                ->color($count > 0 ? 'warning' : 'gray')
                ->url(ReviewResource::getUrl('index')),
        ];
    }
}
