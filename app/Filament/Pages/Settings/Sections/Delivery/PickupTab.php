<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Пункты выдачи» (PP-01, PP-08): appears with part 2 of stage 32.
 */
final class PickupTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('pickup')
            ->label(__('delivery_settings.tabs.pickup'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
