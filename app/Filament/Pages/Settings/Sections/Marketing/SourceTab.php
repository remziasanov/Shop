<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Источники заказов» (AN-15). Stage 25 T3 captures the source and removes `->hidden()`.
 */
final class SourceTab
{
    public static function make(): Tab
    {
        return Tab::make('source')
            ->label(__('marketing.tabs.source'))
            ->hidden()
            ->schema([
                Toggle::make('source_enabled')->label(__('analytics.fields.source_enabled')),
            ]);
    }
}
