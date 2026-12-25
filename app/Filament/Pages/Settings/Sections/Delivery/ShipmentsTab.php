<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Отправления и трекинг» (SH-01, TK-01): appears with part 3 of stage 32.
 */
final class ShipmentsTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('shipments')
            ->label(__('delivery_settings.tabs.shipments'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
