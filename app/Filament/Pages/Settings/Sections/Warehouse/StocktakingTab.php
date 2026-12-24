<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Инвентаризация» (IV-01). Part 3 of stage 29 adds the fields and makes the tab live.
 */
final class StocktakingTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('stocktaking')
            ->label(__('warehouse.settings.tabs.stocktaking'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
