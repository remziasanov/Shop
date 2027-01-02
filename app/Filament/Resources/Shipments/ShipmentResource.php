<?php

declare(strict_types=1);

namespace App\Filament\Resources\Shipments;

use App\Enums\CarrierCode;
use App\Enums\DeliveryState;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Support\EmptyState;
use App\Models\Shipment;
use App\Services\Delivery\Carriers\CarrierManager;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** «Продажи → Отправления» (SH-10): view only, the row leads to the order. Access by ShipmentPolicy. */
class ShipmentResource extends Resource
{
    protected static ?string $model = Shipment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 45;

    protected static ?string $slug = 'shipments';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getModelLabel(): string
    {
        return __('shipments.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('shipments.plural');
    }

    public static function table(Table $table): Table
    {
        $listed = app(CarrierManager::class)->listed();
        $states = fn (array $cases): array => array_combine(array_map(fn ($c): string => $c->value, $cases), array_map(fn ($c): string => $c->label(), $cases));

        return EmptyState::apply($table, 'shipments')
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('order:id,number'))
            ->recordUrl(fn (Shipment $record): string => OrderResource::getUrl('view', ['record' => $record->order_id]))
            ->columns([
                TextColumn::make('order.number')->label(__('shipments.fields.order')),
                TextColumn::make('carrier')->label(__('shipments.fields.carrier'))->formatStateUsing(fn (CarrierCode $state): string => $state->label()),
                TextColumn::make('tracking_number')->label(__('shipments.fields.number'))->placeholder('—')->searchable(),
                TextColumn::make('state')->label(__('shipments.fields.state'))->badge()->formatStateUsing(fn (ShipmentState $state): string => $state->label()),
                TextColumn::make('delivery_state')->label(__('shipments.fields.delivery_state'))->formatStateUsing(fn (DeliveryState $state): string => $state->label())->placeholder('—'),
                TextColumn::make('created_at')->label(__('shipments.fields.created_at'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('problem')->label(__('shipments.fields.problem'))->badge()->color('danger')
                    ->state(fn (Shipment $record): ?ShipmentProblem => $record->getAttribute('problem_resolved_at') === null ? $record->problem : null)
                    ->formatStateUsing(fn (ShipmentProblem $state): string => $state->label())->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('carrier')->label(__('shipments.fields.carrier'))->options($states($listed)),
                SelectFilter::make('state')->label(__('shipments.fields.state'))->options($states(ShipmentState::cases())),
                Filter::make('problems')->label(__('shipments.fields.problems_only'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('problem')->whereNull('problem_resolved_at')),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('shipments.fields.from')),
                        DatePicker::make('until')->label(__('shipments.fields.until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date): Builder => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date): Builder => $q->whereDate('created_at', '<=', $date))),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListShipments::route('/')];
    }
}
