<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\ProductKind;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Bundles\BundleFeatures;
use App\Services\Users\PermissionService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * BN-49: bundles that cannot be sold because of a component, with a link to the filtered list. One COUNT, only while
 * bundles are on and one exists.
 */
class BundleAttentionWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return app(BundleFeatures::class)->active() && app(PermissionService::class)->allowsCurrent('products.view');
    }

    protected function getColumns(): int
    {
        return 1;
    }

    protected function getStats(): array
    {
        $count = Product::query()->where('kind', ProductKind::Bundle->value)->whereNotNull('bundle_issue')->count();

        return [
            Stat::make(__('bundles.admin.attention'), $count)
                ->color($count > 0 ? 'warning' : 'gray')
                ->url(ProductResource::getUrl('index', ['filters' => ['bundle_attention' => ['isActive' => true]]])),
        ];
    }
}
