<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Яндекс Метрика» (AN-01). Stage 25 T3 builds the counter, adds the warnings (SF-84 manual code, banner off) and the
 * policy paragraph (NF-78), and makes `isLive()` return true.
 */
final class MetrikaTab
{
    /** Whether the feature exists: until then the tab is hidden. Stage 25 T3 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('metrika')
            ->label(__('marketing.tabs.metrika'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('metrika_enabled')->label(__('analytics.fields.metrika_enabled'))->live(),
                TextInput::make('metrika_counter_id')
                    ->label(__('analytics.fields.metrika_counter_id'))
                    ->helperText(__('analytics.hints.metrika_counter_id'))
                    ->regex('/^\d{1,12}$/D')
                    ->maxLength(12)
                    ->required(fn (Get $get): bool => (bool) $get('metrika_enabled')),
                Toggle::make('metrika_ecommerce')->label(__('analytics.fields.metrika_ecommerce')),
                Toggle::make('metrika_webvisor')
                    ->label(__('analytics.fields.metrika_webvisor'))
                    ->helperText(__('analytics.hints.metrika_webvisor')),
                Toggle::make('metrika_miniapp')->label(__('analytics.fields.metrika_miniapp')),
                Toggle::make('metrika_require_consent')->label(__('analytics.fields.metrika_require_consent')),
            ])
            ->columns(2);
    }
}
