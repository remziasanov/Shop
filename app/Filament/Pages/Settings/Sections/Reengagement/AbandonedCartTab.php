<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Брошенная корзина» — the feature of part 3; hidden (and its value not saved) until then.
 */
final class AbandonedCartTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('abandoned_cart')
            ->label(__('reengagement.settings.tabs.abandoned_cart'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('abandoned_cart_enabled')
                    ->label(__('reengagement.settings.fields.abandoned_cart_enabled'))
                    // SB-01: not without the consent switch.
                    ->disabled(fn (Get $get): bool => ! $get('consent_enabled'))
                    ->helperText(fn (Get $get): string => $get('consent_enabled') ? '' : __('reengagement.settings.hints.needs_consent')),
            ]);
    }
}
