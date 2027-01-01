<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Filament\Support\FeatureStatus;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Settings\OrderDeskSettings;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Отправления и трекинг» (SH-01, TK-01, TK-08…TK-10). Without a service to connect every switch is locked with a plain
 * explanation.
 */
final class ShipmentsTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $carriers = app(CarrierManager::class);
        // The first thing that stands in the way, as a text key; null = the switch may be used.
        $blocked = function (Get $get) use ($carriers): ?string {
            return match (true) {
                ! $carriers->hasDrivers() => 'no_shipments',
                ! $get('carriers_enabled') => 'needs_carriers',
                ! app(OrderDeskSettings::class)->tracking_enabled => 'needs_tracking_number',
                default => null,
            };
        };
        $switch = fn (string $name, ?string $policy = null): Toggle => Toggle::make($name)
            ->label(__('delivery_settings.fields.'.$name))
            ->live()
            ->helperText(fn (Get $get): string => __('delivery_settings.hints.'.($blocked($get) ?? ($policy !== null && ! $get($policy) ? 'needs_policy' : $name))))
            ->disabled(fn (Get $get): bool => $blocked($get) !== null || ($policy !== null && ! $get($policy)));
        $number = fn (string $name, int $min, int $max): TextInput => TextInput::make($name)
            ->label(__('delivery_settings.fields.'.$name))->integer()->minValue($min)->maxValue($max)->required();
        $flag = fn (string $name): Toggle => Toggle::make($name)->label(__('delivery_settings.fields.'.$name));

        return Tab::make('shipments')
            ->label(__('delivery_settings.tabs.shipments'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make(['shipments', 'auto_tracking']),
                $switch('shipments_enabled', 'policy_updated'),
                $switch('tracking_enabled'),
                $flag('track_manual'),
                $number('track_interval_hours', 1, 24),
                $number('track_batch', 10, 200),
                $number('track_max_days', 14, 120),
                $switch('auto_shipped'),
                $switch('auto_completed'),
                $number('auto_complete_delay_hours', 0, 168),
                $flag('auto_complete_paid_only'),
                $flag('notify_shipment_arrived'),
                $flag('notify_shipment_courier'),
                $flag('notify_shipment_problem'),
            ]);
    }
}
