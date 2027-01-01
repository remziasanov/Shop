<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Discounts;

use App\Enums\DiscountFloor;
use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Общее» (DS-01, DS-11).
 */
final class GeneralTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('general')
            ->label(__('discounts.settings.tabs.general'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('auto_discounts'),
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
