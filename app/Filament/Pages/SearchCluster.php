<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * «Каталог → Поиск» (SR-02, SR-06): the synonyms and «Искали — не нашли» tabs.
 */
class SearchCluster extends Cluster
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?int $navigationSort = 60;

    protected static ?string $slug = 'search';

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
        return __('search_admin.navigation');
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return __('search_admin.navigation');
    }
}
