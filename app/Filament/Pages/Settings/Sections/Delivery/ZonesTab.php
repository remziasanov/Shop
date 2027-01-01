<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Зоны и тарифы» (DZ-01, DZ-06).
 */
final class ZonesTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('zones')
            ->label(__('delivery_settings.tabs.zones'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('zones'),
                Toggle::make('zones_enabled')
                    ->label(__('delivery_settings.fields.zones_enabled'))
                    ->helperText(__('delivery_settings.hints.zones_enabled')),
                Textarea::make('no_delivery_text')
                    ->label(__('delivery_settings.fields.no_delivery_text'))
                    ->placeholder(__('delivery.checkout.no_delivery'))
                    ->rows(2)
                    ->maxLength(500),
            ]);
    }
}
