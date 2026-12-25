<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Цепочки» — the feature of part 3; hidden (and its value not saved) until then.
 */
final class ChainsTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('chains')
            ->label(__('reengagement.settings.tabs.chains'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('chains_enabled')
                    ->label(__('reengagement.settings.fields.chains_enabled'))
                    // SB-01: not without the consent switch.
                    ->disabled(fn (Get $get): bool => ! $get('consent_enabled'))
                    ->helperText(fn (Get $get): string => $get('consent_enabled') ? '' : __('reengagement.settings.hints.needs_consent')),
            ]);
    }
}
