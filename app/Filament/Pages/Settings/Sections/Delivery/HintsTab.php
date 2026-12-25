<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Подсказки адреса» (AH-01): appears with part 4 of stage 32.
 */
final class HintsTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('hints')
            ->label(__('delivery_settings.tabs.hints'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
