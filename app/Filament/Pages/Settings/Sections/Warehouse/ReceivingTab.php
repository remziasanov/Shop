<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Приёмка» (RC-01). Part 2 of stage 29 adds the fields and makes the tab live.
 */
final class ReceivingTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('receiving')
            ->label(__('warehouse.settings.tabs.receiving'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
