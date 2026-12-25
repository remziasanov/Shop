<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Журнал» (DL-14): appears with part 2 of stage 32.
 */
final class JournalTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('journal')
            ->label(__('delivery_settings.tabs.journal'))
            ->hidden(! self::isLive())
            ->schema([]);
    }
}
