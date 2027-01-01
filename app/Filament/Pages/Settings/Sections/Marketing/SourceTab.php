<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Источники заказов» (AN-15).
 */
final class SourceTab
{
    /** Whether the feature exists: until then the tab is hidden. Stage 25 T3 flips it. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('source')
            ->label(__('marketing.tabs.source'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('source'),
                Toggle::make('source_enabled')
                    ->label(__('analytics.fields.source_enabled'))
                    ->helperText(__('analytics.hints.source_enabled')),
            ]);
    }
}
