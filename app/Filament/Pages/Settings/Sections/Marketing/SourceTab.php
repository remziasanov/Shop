<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Источники заказов» (AN-15). Stage 25 T3 captures the source and makes `isLive()` return true.
 */
final class SourceTab
{
    /** Whether the feature exists: until then the tab is hidden. Stage 25 T3 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('source')
            ->label(__('marketing.tabs.source'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('source_enabled')->label(__('analytics.fields.source_enabled')),
            ]);
    }
}
