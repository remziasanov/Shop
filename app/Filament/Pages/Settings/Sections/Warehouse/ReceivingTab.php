<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use App\Enums\ReceivingCostMode;
use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Приёмка» (RC-01, RC-07).
 */
final class ReceivingTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('receiving')
            ->label(__('warehouse.settings.tabs.receiving'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('receiving'),
                Toggle::make('receiving_enabled')
                    ->label(__('warehouse.settings.fields.receiving_enabled'))
                    ->helperText(__('warehouse.settings.hints.receiving_enabled')),
                Toggle::make('receiving_update_costs')
                    ->label(__('warehouse.settings.fields.receiving_update_costs'))
                    ->helperText(__('warehouse.settings.hints.receiving_update_costs')),
                Select::make('receiving_cost_mode')
                    ->label(__('warehouse.settings.fields.receiving_cost_mode'))
                    ->helperText(__('warehouse.settings.hints.receiving_cost_mode'))
                    ->options(ReceivingCostMode::options())
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->required(),
            ]);
    }
}
