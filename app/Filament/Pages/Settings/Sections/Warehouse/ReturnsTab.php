<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Возвраты» (RT-01). Part 4 of stage 29 adds the fields and makes the tab live.
 */
final class ReturnsTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('returns')
            ->label(__('warehouse.settings.tabs.returns'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
