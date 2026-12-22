<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Поисковые системы и ИИ» (FD-26). Stage 25 T2 builds llms.txt and removes `->hidden()`.
 */
final class SearchTab
{
    public static function make(): Tab
    {
        return Tab::make('search')
            ->label(__('marketing.tabs.search'))
            ->hidden()
            ->schema([
                Toggle::make('llms_enabled')->label(__('marketing.search.fields.llms_enabled')),
                Textarea::make('llms_intro')
                    ->label(__('marketing.search.fields.llms_intro'))
                    ->helperText(__('marketing.search.hints.llms_intro'))
                    ->rows(4)
                    ->maxLength(2000),
            ]);
    }
}
