<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Enums\CarrierCode;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\PickupSync;
use App\Services\Delivery\SyncReport;
use App\Settings\DeliverySettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Пункты выдачи» (PP-01, PP-05, PP-08): the switches, the map key and the report of each service.
 */
final class PickupTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $carriers = app(CarrierManager::class);
        $reports = [];

        foreach ($carriers->listed() as $code) {
            if ($carriers->implemented($code) && $carriers->driver($code)->capabilities()->pickupPoints) {
                $reports[] = self::report($code);
            }
        }

        return Tab::make('pickup')
            ->label(__('delivery_settings.tabs.pickup'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('pickup_enabled')
                    ->label(__('delivery_settings.fields.pickup_enabled'))
                    ->helperText(fn (Get $get): string => __('delivery_settings.hints.'.match (true) {
                        ! $carriers->hasDrivers() => 'no_drivers',
                        ! $get('carriers_enabled') => 'needs_carriers',
                        default => 'pickup_enabled',
                    }))
                    ->disabled(fn (Get $get): bool => ! $carriers->hasDrivers() || ! $get('carriers_enabled')),
                // NF-132: the provider of the map sees the visitor, the policy has to say so first.
                Checkbox::make('policy_updated')
                    ->label(__('delivery_settings.fields.policy_updated'))
                    ->live(),
                Toggle::make('pickup_map_enabled')
                    ->label(__('delivery_settings.fields.pickup_map_enabled'))
                    ->helperText(fn (Get $get): string => __('delivery_settings.hints.'.($get('policy_updated') ? 'pickup_map_enabled' : 'needs_policy')))
                    ->disabled(fn (Get $get): bool => ! $get('policy_updated'))
                    ->live(),
                TextInput::make('map_key_input')
                    ->label(__('delivery_settings.fields.pickup_map_key'))
                    ->helperText(__('delivery_settings.hints.pickup_map_key'))
                    ->password()
                    ->autocomplete('new-password')
                    ->maxLength(200)
                    ->placeholder(fn (): ?string => filled(app(DeliverySettings::class)->pickup_map_key) ? __('delivery_settings.key_saved') : null)
                    ->visible(fn (Get $get): bool => (bool) $get('pickup_map_enabled'))
                    ->dehydrated(false),
                ...$reports,
            ]);
    }

    private static function report(CarrierCode $code): Section
    {
        return Section::make($code->label())
            ->visible(fn (): bool => app(PickupSync::class)->loads($code))
            ->schema([
                Text::make(function () use ($code): string {
                    $report = app(SyncReport::class)->of($code);
                    $last = $report['last'];
                    $text = __('delivery_settings.sync.report', [
                        'points' => $report['points'],
                        'cities' => $report['cities'],
                        'success' => $report['success']?->format('d.m.Y H:i') ?? __('delivery_settings.sync.never'),
                        'last' => $last === null ? __('delivery_settings.sync.never') : __('delivery_settings.sync.state.'.$last->state->value).($last->error === null ? '' : ': '.$last->error),
                    ]);

                    return $report['stale'] ? $text.' '.__('delivery_settings.sync.stale', ['days' => SyncReport::WARN_DAYS]) : $text;
                }),
                Actions::make([
                    Action::make('sync_'.$code->value)
                        ->label(__('delivery_settings.actions.sync'))
                        ->visible(fn (ManageDeliverySettings $livewire): bool => $livewire->canEdit())
                        ->action(fn (ManageDeliverySettings $livewire) => $livewire->syncPoints($code)),
                ]),
            ]);
    }
}
