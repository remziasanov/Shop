<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Поисковые системы и ИИ» (FD-26).
 */
final class SearchTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('search')
            ->label(__('marketing.tabs.search'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('llms'),
                Toggle::make('llms_enabled')->label(__('marketing.search.fields.llms_enabled'))->helperText(__('marketing.search.hints.llms_enabled')),
                Textarea::make('llms_intro')
                    ->label(__('marketing.search.fields.llms_intro'))
                    ->helperText(__('marketing.search.hints.llms_intro'))
                    ->rows(4)
                    ->maxLength(2000),
            ]);
    }
}
