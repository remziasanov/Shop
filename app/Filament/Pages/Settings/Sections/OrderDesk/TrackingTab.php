<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Трек-номер» (TR-01, TR-02, TR-05, TR-06). Task C adds the template rules of TR-03 and the «Проверить» action.
 */
final class TrackingTab
{
    /** Whether the feature exists: until then the tab is hidden. Task C of stage 26 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('tracking')
            ->label(__('order_desk.tabs.tracking'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('tracking_enabled')->label(__('order_desk.fields.tracking_enabled')),
                Toggle::make('tracking_required')->label(__('order_desk.fields.tracking_required')),
                Toggle::make('tracking_notify_shipped')->label(__('order_desk.fields.tracking_notify_shipped')),
                Repeater::make('shipping_carriers')
                    ->label(__('order_desk.fields.shipping_carriers'))
                    ->maxItems(20)
                    ->reorderable()
                    ->schema([
                        TextInput::make('code')
                            ->label(__('order_desk.fields.carrier_code'))
                            ->helperText(__('order_desk.hints.carrier_code'))
                            ->required()
                            ->distinct()
                            ->maxLength(32)
                            ->regex('/^[a-z0-9_-]+$/'),
                        TextInput::make('name')->label(__('order_desk.fields.carrier_name'))->required()->maxLength(60),
                        TextInput::make('url_template')
                            ->label(__('order_desk.fields.carrier_url_template'))
                            ->helperText(__('order_desk.hints.carrier_url_template'))
                            ->maxLength(300),
                        Toggle::make('active')->label(__('order_desk.fields.carrier_active'))->default(true),
                    ])
                    ->columns(2),
            ]);
    }
}
