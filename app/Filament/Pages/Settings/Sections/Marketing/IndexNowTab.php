<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «IndexNow» (FD-15). Stage 25 T2 creates the key, adds the state and the actions (FD-21) and makes `isLive()` return true.
 */
final class IndexNowTab
{
    /** Whether the feature exists: until then the tab is hidden. Stage 25 T2 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('indexnow')
            ->label(__('marketing.tabs.indexnow'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('indexnow_enabled')->label(__('indexnow.fields.indexnow_enabled')),
                // Read only and never saved from the form: the key is created by the service.
                TextInput::make('indexnow_key')
                    ->label(__('indexnow.fields.indexnow_key'))
                    ->helperText(__('indexnow.hints.indexnow_key'))
                    ->readOnly()
                    ->dehydrated(false),
            ]);
    }
}
