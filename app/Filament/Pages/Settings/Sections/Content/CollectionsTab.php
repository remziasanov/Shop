<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Content;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Подборки» (NF-97, CL-01).
 */
final class CollectionsTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('collections')
            ->label(__('blocks.settings.tabs.collections'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('collections'),
                Toggle::make('collections_enabled')
                    ->label(__('blocks.settings.fields.collections_enabled'))
                    ->helperText(__('blocks.settings.hints.collections_enabled')),
                TextInput::make('collections_title')->label(__('blocks.settings.fields.collections_title'))->required()->maxLength(100),
                Toggle::make('collections_index_enabled')->label(__('blocks.settings.fields.collections_index_enabled'))->helperText(__('blocks.settings.hints.collections_index_enabled')),
                TextInput::make('collections_index_min_products')
                    ->label(__('blocks.settings.fields.collections_index_min_products'))
                    ->numeric()->integer()->minValue(1)->maxValue(100)->required(),
                TextInput::make('collections_meta_title')->label(__('blocks.settings.fields.collections_meta_title'))->maxLength(255),
                Textarea::make('collections_meta_description')->label(__('blocks.settings.fields.collections_meta_description'))->rows(3)->maxLength(255),
                Toggle::make('collections_in_llms')->label(__('blocks.settings.fields.collections_in_llms')),
            ]);
    }
}
