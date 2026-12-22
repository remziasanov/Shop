<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * «Каталог → Ожидают поступления» (BS-10): the «Товары» and «Подписки» tabs.
 */
class BackInStockCluster extends Cluster
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static ?int $navigationSort = 55;

    protected static ?string $slug = 'back-in-stock';

    public static function canAccess(): bool
    {
        return static::canAccessClusteredComponents();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.catalog');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('back_in_stock.admin.navigation');
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return __('back_in_stock.admin.navigation');
    }
}
