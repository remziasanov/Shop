<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Enums\CarrierCode;
use App\Enums\DeclaredValue;
use App\Enums\ShipmentEnvironment;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Support\FeatureStatus;
use App\Services\Delivery\Carriers\CarrierBreaker;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Regions;
use App\Settings\DeliverySettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Службы доставки» (DL-01…DL-05): the global switch and one section per service with its honest driver status. A service
 * without a driver shows only that. Keys are written only: the fields are always empty.
 */
final class CarriersTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $carriers = app(CarrierManager::class);

        return Tab::make('carriers')
            ->label(__('delivery_settings.tabs.carriers'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('carriers'),
                Toggle::make('carriers_enabled')
                    ->label(__('delivery_settings.fields.carriers_enabled'))
                    ->helperText(fn (Get $get): string => __('delivery_settings.hints.'.match (true) {
                        ! $carriers->hasDrivers() => 'no_drivers',
                        ! $get('dimensions_enabled') => 'needs_dimensions',
                        default => 'carriers_enabled',
                    }))
                    ->disabled(fn (Get $get): bool => ! $carriers->hasDrivers() || ! $get('dimensions_enabled')),
                TextInput::make('quote_cache_hours')
                    ->label(__('delivery_settings.fields.quote_cache_hours'))
                    ->integer()->minValue(1)->maxValue(24)->required(),
                TextInput::make('handling_days')
                    ->label(__('delivery_settings.fields.handling_days'))
                    ->integer()->minValue(0)->maxValue(30)->required(),
                ...array_map(fn (CarrierCode $code): Section => self::section($code, $carriers), $carriers->listed()),
            ]);
    }

    private static function section(CarrierCode $code, CarrierManager $carriers): Section
    {
        if (! $carriers->implemented($code)) {
            return Section::make($code->label())->schema([
                Text::make(__('delivery.driver_status.not_implemented')),
            ]);
        }

        $driver = $carriers->driver($code);
        $config = fn (string $name): string => $code->setting('config').'.'.$name;
        $keys = [];

        foreach ($driver->credentialFields() as $field) {
            $keys[] = TextInput::make('secret_'.$code->value.'_'.$field->name)
                ->label($field->label)
                ->password()
                ->autocomplete('new-password')
                ->maxLength(500)
                ->placeholder(fn (): ?string => isset(app(CarrierManager::class)->secrets($code)[$field->name]) ? __('delivery_settings.key_saved') : null)
                ->dehydrated(false);
        }

        return Section::make($code->label())->columns(['default' => 1, 'md' => 2])->schema([
            Text::make($driver->status()->label())->columnSpanFull(),
            Text::make(fn (): string => self::state($code))->columnSpanFull(),
            Toggle::make($code->setting('enabled'))->label(__('delivery_settings.fields.enabled'))->helperText(__('delivery_settings.hints.enabled')),
            Checkbox::make($code->setting('unverified_accepted'))
                ->label(__('delivery_settings.fields.unverified_accepted'))
                ->visible($driver->status()->needsAcceptance()),
            Select::make($config('environment'))
                ->label(__('delivery_settings.fields.environment'))
                ->helperText(__('delivery_settings.hints.environment'))
                ->options(array_combine(array_column(ShipmentEnvironment::cases(), 'value'), array_map(fn (ShipmentEnvironment $e): string => __('delivery_settings.environment.'.$e->value), ShipmentEnvironment::cases())))
                ->formatStateUsing(fn (?string $state): string => $state ?? ShipmentEnvironment::Test->value)
                ->selectablePlaceholder(false),
            ...$keys,
            Select::make($config('origin_region'))->label(__('delivery_settings.fields.origin_region'))->helperText(__('delivery_settings.hints.origin_region'))->options(fn (): array => Regions::options())->searchable()->native(false),
            TextInput::make($config('origin_city'))->label(__('delivery_settings.fields.origin_city'))->maxLength(100),
            TextInput::make($config('origin_postal'))->label(__('delivery_settings.fields.origin_postal'))->regex('/^\d{6}$/'),
            TextInput::make($config('origin_point_code'))->label(__('delivery_settings.fields.origin_point_code'))->maxLength(64),
            TextInput::make($config('sender_name'))->label(__('delivery_settings.fields.sender_name'))->maxLength(150),
            TextInput::make($config('sender_phone'))->label(__('delivery_settings.fields.sender_phone'))->maxLength(32),
            TagsInput::make($config('tariffs'))->label(__('delivery_settings.fields.tariffs'))->helperText(__('delivery_settings.hints.tariffs')),
            TextInput::make($config('max_weight_g'))->label(__('delivery_settings.fields.max_weight_g'))->integer()->minValue(1)->maxValue(1_000_000)->placeholder('30000'),
            TextInput::make($config('max_side_mm'))->label(__('delivery_settings.fields.max_side_mm'))->integer()->minValue(1)->maxValue(20_000),
            Select::make($config('declared_value'))
                ->label(__('delivery_settings.fields.declared_value'))
                ->helperText(__('delivery_settings.hints.declared_value'))
                ->options(array_combine(array_column(DeclaredValue::cases(), 'value'), array_map(fn (DeclaredValue $v): string => __('delivery_settings.declared.'.$v->value), DeclaredValue::cases())))
                ->formatStateUsing(fn (?string $state): string => $state ?? DeclaredValue::Items->value)
                ->selectablePlaceholder(false),
            TextInput::make($config('requests_per_minute'))->label(__('delivery_settings.fields.requests_per_minute'))->integer()->minValue(1)->maxValue(600)->placeholder('60'),
            Toggle::make($config('create_shipments'))
                ->label(__('delivery_settings.fields.create_shipments'))
                ->formatStateUsing(fn (mixed $state): bool => (bool) ($state ?? true))
                ->visible($driver->capabilities()->shipments),
            Toggle::make($config('track'))
                ->label(__('delivery_settings.fields.track'))
                ->formatStateUsing(fn (mixed $state): bool => (bool) ($state ?? true))
                ->visible($driver->capabilities()->tracking),
            Toggle::make($config('cod'))
                ->label(__('delivery_settings.fields.cod'))
                ->helperText(__('delivery_settings.hints.cod'))
                ->visible($driver->capabilities()->cashOnDelivery),
            Toggle::make($config('send_email'))
                ->label(__('delivery_settings.fields.send_email'))
                ->visible($driver->capabilities()->shipments),
            Toggle::make($config('load_points'))
                ->label(__('delivery_settings.fields.load_points'))
                ->formatStateUsing(fn (mixed $state): bool => (bool) ($state ?? true))
                ->visible($driver->capabilities()->pickupPoints),
            Select::make($config('regions'))
                ->label(__('delivery_settings.fields.regions'))
                ->helperText(__('delivery_settings.hints.regions'))
                ->multiple()
                ->options(fn (): array => Regions::options())
                ->native(false)
                ->visible($driver->capabilities()->pickupPoints),
            Actions::make([
                Action::make('check_'.$code->value)
                    ->label(__('delivery_settings.actions.check'))
                    ->visible(fn (ManageDeliverySettings $livewire): bool => $livewire->canEdit())
                    ->action(fn (ManageDeliverySettings $livewire) => $livewire->checkCarrier($code)),
                Action::make('forget_'.$code->value)
                    ->label(__('delivery_settings.actions.delete_keys'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('help_actions.delivery.carrier_forget'))
                    ->visible(fn (ManageDeliverySettings $livewire): bool => $livewire->canEdit() && app(CarrierManager::class)->secrets($code) !== [])
                    ->action(fn (ManageDeliverySettings $livewire) => $livewire->deleteCarrierKeys($code)),
            ])->columnSpanFull(),
        ]);
    }

    /** The result of the last check and a pause of the breaker (DL-05, DL-10). */
    private static function state(CarrierCode $code): string
    {
        $carriers = app(CarrierManager::class);
        $until = app(CarrierBreaker::class)->openUntil($code);
        $checked = $carriers->checked($code);
        /** @var array<string, string>|null $row */
        $row = app(DeliverySettings::class)->{$code->setting('check')};

        $text = $checked === null
            ? __('delivery_settings.check_none')
            : __('delivery_settings.check_result', ['result' => $checked->label(), 'date' => CarbonImmutable::parse((string) ($row['at'] ?? 'now'))->format('d.m.Y H:i')]);

        return $until === null ? $text : $text.' '.__('delivery_settings.paused', ['time' => $until->format('H:i')]);
    }
}
