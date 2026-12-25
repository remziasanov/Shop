<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Службы доставки» (DL-01…DL-10): appears with part 2 of stage 32.
 */
final class CarriersTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('carriers')
            ->label(__('delivery_settings.tabs.carriers'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
