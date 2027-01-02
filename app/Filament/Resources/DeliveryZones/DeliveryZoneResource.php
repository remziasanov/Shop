<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryZones;

use App\Filament\Resources\DeliveryZones\Actions\ZoneActions;
use App\Filament\Resources\DeliveryZones\Pages\CreateDeliveryZone;
use App\Filament\Resources\DeliveryZones\Pages\EditDeliveryZone;
use App\Filament\Resources\DeliveryZones\Pages\ListDeliveryZones;
use App\Filament\Resources\DeliveryZones\Schemas\DeliveryZoneForm;
use App\Filament\Support\EmptyState;
use App\Models\DeliveryZone;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** «Продажи → Зоны доставки» (DZ-04, DZ-09). Access by DeliveryZonePolicy, which also covers the switch. */
class DeliveryZoneResource extends Resource
{
    protected static ?string $model = DeliveryZone::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 45;

    protected static ?string $slug = 'delivery-zones';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getModelLabel(): string
    {
        return __('delivery_zones.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('delivery_zones.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return DeliveryZoneForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'delivery_zones', [
            CreateAction::make(),
            ZoneActions::upload(),
        ])
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->label(__('delivery_zones.fields.name'))->searchable()->wrap(),
                TextColumn::make('places_count')->counts('places')->label(__('delivery_zones.fields.places_count')),
                TextColumn::make('rates_count')->counts('rates')->label(__('delivery_zones.fields.rates_count')),
                IconColumn::make('is_default')->boolean()->label(__('delivery_zones.fields.is_default')),
                IconColumn::make('is_active')->boolean()->label(__('delivery_zones.fields.is_active')),
                TextColumn::make('sort_order')->label(__('delivery_zones.fields.sort_order'))->sortable(),
            ])
            ->recordActions([ZoneActions::edit(), ZoneActions::delete()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveryZones::route('/'),
            'create' => CreateDeliveryZone::route('/create'),
            'edit' => EditDeliveryZone::route('/{record}/edit'),
        ];
    }
}
