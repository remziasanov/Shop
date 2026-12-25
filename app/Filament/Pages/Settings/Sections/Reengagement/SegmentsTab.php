<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Сегменты» — the feature of part 2; hidden (and its value not saved) until then.
 */
final class SegmentsTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('segments')
            ->label(__('reengagement.settings.tabs.segments'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('segments_enabled')
                    ->label(__('reengagement.settings.fields.segments_enabled')),
            ]);
    }
}
