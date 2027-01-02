<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryRequests;

use App\Enums\CarrierCode;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Filament\Resources\DeliveryRequests\Pages\ListDeliveryRequests;
use App\Filament\Support\EmptyState;
use App\Models\DeliveryRequest;
use App\Services\Delivery\Carriers\CarrierManager;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** «Настройки → Доставка → Журнал» (DL-14): opened from the settings tab; access by DeliveryRequestPolicy. */
class DeliveryRequestResource extends Resource
{
    protected static ?string $model = DeliveryRequest::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'delivery-journal';

    protected static bool $shouldRegisterNavigation = false;

    protected static bool $isGloballySearchable = false;

    public static function getModelLabel(): string
    {
        return __('delivery_journal.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('delivery_journal.plural');
    }

    public static function table(Table $table): Table
    {
        $cases = fn (array $cases, string $group): array => array_combine(
            array_map(fn ($case): string => $case->value, $cases),
            array_map(fn ($case): string => __('delivery_journal.'.$group.'.'.$case->value), $cases),
        );
        $listed = app(CarrierManager::class)->listed();
        $carriers = array_combine(array_map(fn (CarrierCode $c): string => $c->value, $listed), array_map(fn (CarrierCode $c): string => $c->label(), $listed));

        return EmptyState::apply($table, 'delivery_requests')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('delivery_journal.fields.created_at'))->dateTime('d.m.Y H:i:s'),
                TextColumn::make('carrier')->label(__('delivery_journal.fields.carrier'))->formatStateUsing(fn (string $state): string => $carriers[$state] ?? $state),
                TextColumn::make('operation')->label(__('delivery_journal.fields.operation'))->formatStateUsing(fn (DeliveryRequestOperation $state): string => __('delivery_journal.operation.'.$state->value)),
                TextColumn::make('outcome')->label(__('delivery_journal.fields.outcome'))->badge()->formatStateUsing(fn (DeliveryRequestOutcome $state): string => __('delivery_journal.outcome.'.$state->value)),
                TextColumn::make('failure_kind')->label(__('delivery_journal.fields.failure'))->formatStateUsing(fn ($state): string => __('delivery_journal.failure.'.$state->value)),
                TextColumn::make('http_status')->label(__('delivery_journal.fields.status')),
                TextColumn::make('duration_ms')->label(__('delivery_journal.fields.duration')),
                TextColumn::make('unknown_codes')->label(__('delivery_journal.fields.unknown_codes'))
                    ->formatStateUsing(fn (int $state): string => $state === 0 ? '' : (string) $state),
                TextColumn::make('order.number')->label(__('delivery_journal.fields.order'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('shipment_id')->label(__('delivery_journal.fields.shipment'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('carrier')->label(__('delivery_journal.fields.carrier'))->options($carriers),
                SelectFilter::make('operation')->label(__('delivery_journal.fields.operation'))->options($cases(DeliveryRequestOperation::cases(), 'operation')),
                SelectFilter::make('outcome')->label(__('delivery_journal.fields.outcome'))->options($cases(DeliveryRequestOutcome::cases(), 'outcome')),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListDeliveryRequests::route('/')];
    }
}
