<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Представления» (RP-18). Task D adds the list of ready-made views (RP-19, stored as the hidden ones).
 */
final class ViewsTab
{
    /** Whether the feature exists: until then the tab is hidden. Task D of stage 26 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('views')
            ->label(__('order_desk.tabs.views'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('saved_views_enabled')->label(__('order_desk.fields.saved_views_enabled')),
            ]);
    }
}
