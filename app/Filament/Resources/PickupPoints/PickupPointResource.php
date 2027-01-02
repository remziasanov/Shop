<?php

declare(strict_types=1);

namespace App\Filament\Resources\PickupPoints;

use App\Enums\CarrierCode;
use App\Enums\PickupPointType;
use App\Filament\Resources\PickupPoints\Pages\ListPickupPoints;
use App\Filament\Support\EmptyState;
use App\Jobs\RebuildDeliveryCities;
use App\Models\PickupPoint;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Delivery\Regions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** «Продажи → Пункты выдачи» (PP-06): view only, plus «Скрыть на витрине». Access by PickupPointPolicy. */
class PickupPointResource extends Resource
{
    protected static ?string $model = PickupPoint::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 46;

    protected static ?string $slug = 'pickup-points';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getModelLabel(): string
    {
        return __('pickup_points.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('pickup_points.plural');
    }

    public static function table(Table $table): Table
    {
        $listed = app(CarrierManager::class)->listed();
        $carriers = array_combine(array_map(fn (CarrierCode $c): string => $c->value, $listed), array_map(fn (CarrierCode $c): string => $c->label(), $listed));
        $types = array_combine(array_map(fn (PickupPointType $t): string => $t->value, PickupPointType::cases()), array_map(fn (PickupPointType $t): string => __('pickup_points.type.'.$t->value), PickupPointType::cases()));

        return EmptyState::apply($table, 'pickup_points')
            ->defaultSort('address')
            ->searchable()
            ->searchUsing(function (Builder $query, string $search): void {
                $query->where(fn (Builder $inner): Builder => $inner
                    ->where('address_key', 'like', '%'.PickupPointSearch::normalize($search).'%')
                    ->orWhere('city_key', 'like', PickupPointSearch::normalize($search).'%')
                    ->orWhere('code', trim($search)));
            })
            ->columns([
                TextColumn::make('carrier')->label(__('pickup_points.fields.carrier'))->formatStateUsing(fn (CarrierCode $state): string => $state->label()),
                TextColumn::make('type')->label(__('pickup_points.fields.type'))->formatStateUsing(fn (PickupPointType $state): string => __('pickup_points.type.'.$state->value)),
                TextColumn::make('city')->label(__('pickup_points.fields.city')),
                TextColumn::make('address')->label(__('pickup_points.fields.address'))->wrap()->description(fn (PickupPoint $record): string => $record->name),
                TextColumn::make('work_time')->label(__('pickup_points.fields.work_time'))->wrap(),
                IconColumn::make('is_active')->boolean()->label(__('pickup_points.fields.is_active')),
                IconColumn::make('hidden_by_staff')->boolean()->label(__('pickup_points.fields.hidden')),
                TextColumn::make('synced_at')->label(__('pickup_points.fields.synced_at'))->dateTime('d.m.Y H:i'),
            ])
            ->filters([
                SelectFilter::make('carrier')->label(__('pickup_points.fields.carrier'))->options($carriers),
                SelectFilter::make('region_code')->label(__('pickup_points.fields.region'))->options(fn (): array => Regions::options())->searchable(),
                SelectFilter::make('type')->label(__('pickup_points.fields.type'))->options($types),
            ])
            ->recordActions([
                Action::make('toggleHidden')
                    ->label(fn (PickupPoint $record): string => __('pickup_points.actions.'.($record->hidden_by_staff ? 'show' : 'hide')))
                    ->visible(fn (PickupPoint $record): bool => Gate::allows('hide', $record))
                    ->requiresConfirmation()
                    ->action(function (PickupPoint $record): void {
                        Gate::authorize('hide', $record);
                        $record->forceFill(['hidden_by_staff' => ! $record->hidden_by_staff])->save();
                        // PP-03: the cities follow.
                        RebuildDeliveryCities::dispatch(now()->format('Y-m-d H:i:s'));
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPickupPoints::route('/')];
    }
}
