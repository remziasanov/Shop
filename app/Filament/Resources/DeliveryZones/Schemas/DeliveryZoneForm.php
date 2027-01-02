<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryZones\Schemas;

use App\Enums\ZonePlaceType;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Regions;
use App\Services\Delivery\ZoneSaver;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/** The form only collects; every rule is in ZoneSaver. */
final class DeliveryZoneForm
{
    public static function configure(Schema $schema): Schema
    {
        $weightOff = fn (): bool => ! app(DeliveryFeatures::class)->dimensions();

        return $schema->components([
            Section::make(__('delivery_zones.sections.zone'))->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->label(__('delivery_zones.fields.name'))->required()->maxLength(100),
                TextInput::make('sort_order')->label(__('delivery_zones.fields.sort_order'))->helperText(__('delivery_zones.hints.sort_order'))->numeric()->integer()->default(0)->required(),
                Toggle::make('is_active')->label(__('delivery_zones.fields.is_active'))->helperText(__('delivery_zones.hints.is_active'))->default(true),
                Toggle::make('is_default')->label(__('delivery_zones.fields.is_default'))->helperText(__('delivery_zones.hints.is_default')),
            ])->columnSpanFull(),
            Section::make(__('delivery_zones.sections.places'))->schema([
                Repeater::make('places')
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->columns(['default' => 1, 'md' => 3])
                    ->addActionLabel(__('delivery_zones.actions.add_place'))
                    ->schema([
                        Select::make('type')->label(__('delivery_zones.fields.place_type'))->helperText(__('delivery_zones.hints.place_type'))->options(ZonePlaceType::options())->required()->live()->native(false),
                        Select::make('region_code')
                            ->label(__('delivery.checkout.region'))
                            ->helperText(__('delivery_zones.hints.region_code'))
                            ->options(fn (): array => Regions::options())
                            ->searchable()
                            ->native(false)
                            ->required(fn (Get $get): bool => $get('type') !== ZonePlaceType::PostalPrefix->value)
                            ->visible(fn (Get $get): bool => $get('type') !== ZonePlaceType::PostalPrefix->value),
                        TextInput::make('value')
                            ->label(fn (Get $get): string => __($get('type') === ZonePlaceType::PostalPrefix->value ? 'delivery_zones.fields.prefix' : 'delivery.checkout.city'))
                            ->helperText(fn (Get $get): string => $get('type') === ZonePlaceType::PostalPrefix->value ? __('delivery_zones.hints.prefix') : __('delivery_zones.hints.city'))
                            ->maxLength(100)
                            ->required()
                            ->visible(fn (Get $get): bool => $get('type') !== ZonePlaceType::Region->value),
                    ]),
            ])->columnSpanFull(),
            Section::make(__('delivery_zones.sections.rates'))->schema([
                Repeater::make('rates')
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->columns(['default' => 1, 'md' => 3, 'xl' => 6])
                    ->addActionLabel(__('delivery_zones.actions.add_rate'))
                    ->schema([
                        Select::make('method_code')->label(__('delivery_zones.fields.method'))->helperText(__('delivery_zones.hints.method'))->options(fn (): array => app(ZoneSaver::class)->zoneMethods())->required()->native(false),
                        TextInput::make('weight_to')->label(__('delivery_zones.fields.weight_to'))->inputMode('decimal')->readOnly($weightOff)
                            ->helperText(fn (): string => $weightOff() ? __('delivery_zones.hints.weight_off') : __('delivery_zones.hints.weight_to')),
                        TextInput::make('price')->label(__('delivery_zones.fields.price'))->helperText(__('delivery_zones.hints.price'))->inputMode('decimal')->suffix('₽')->required(),
                        TextInput::make('days_min')->label(__('delivery_zones.fields.days_min'))->helperText(__('delivery_zones.hints.days'))->numeric()->integer()->minValue(0)->maxValue(999),
                        TextInput::make('days_max')->label(__('delivery_zones.fields.days_max'))->helperText(__('delivery_zones.hints.days_max'))->numeric()->integer()->minValue(0)->maxValue(999),
                        TextInput::make('extra_per_kg')->label(__('delivery_zones.fields.extra_per_kg'))->helperText(__('delivery_zones.hints.extra_per_kg'))->inputMode('decimal')->suffix('₽')->readOnly($weightOff),
                    ]),
            ])->columnSpanFull(),
        ]);
    }
}
