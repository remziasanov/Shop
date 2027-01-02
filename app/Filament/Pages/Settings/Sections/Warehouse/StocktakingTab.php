<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Инвентаризация» (IV-01, IV-05).
 */
final class StocktakingTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('stocktaking')
            ->label(__('warehouse.settings.tabs.stocktaking'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('stocktaking'),
                Toggle::make('stocktaking_enabled')
                    ->label(__('stocktaking.settings.enabled'))
                    ->helperText(__('stocktaking.hints.stocktaking_enabled')),
                Toggle::make('stocktaking_include_open_orders')
                    ->label(__('stocktaking.settings.include_open_orders'))
                    ->helperText(__('stocktaking.hints.stocktaking_include_open_orders')),
            ]);
    }
}
