<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Рассылки» — the feature of part 4; hidden (and its value not saved) until then.
 */
final class MailingsTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('mailings')
            ->label(__('reengagement.settings.tabs.mailings'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('mailings_enabled')
                    ->label(__('reengagement.settings.fields.mailings_enabled'))
                    // SB-01: not without the consent switch.
                    ->disabled(fn (Get $get): bool => ! $get('consent_enabled'))
                    ->helperText(fn (Get $get): string => $get('consent_enabled') ? '' : __('reengagement.settings.hints.needs_consent')),
            ]);
    }
}
