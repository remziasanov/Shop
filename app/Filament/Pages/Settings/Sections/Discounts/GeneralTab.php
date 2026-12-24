<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Discounts;

use App\Enums\DiscountFloor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Общее» (DS-01, DS-11). Hidden until the feature exists: the owning task switches `isLive()` on.
 */
final class GeneralTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('general')
            ->label(__('discounts.settings.tabs.general'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('enabled')
                    ->label(__('discounts.settings.fields.enabled'))
                    ->helperText(__('discounts.settings.hints.enabled')),
                Select::make('floor')
                    ->label(__('discounts.settings.fields.floor'))
                    ->options(DiscountFloor::options())
                    ->required()
                    ->native(false)
                    ->helperText(__('discounts.settings.hints.floor')),
            ]);
    }
}
