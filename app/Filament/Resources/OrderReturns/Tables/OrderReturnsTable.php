<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Tables;

use App\Enums\ReturnReason;
use App\Enums\StockDocumentStatus;
use App\Models\OrderReturn;
use App\Services\Returns\ReturnPresenter;
use App\Services\Returns\ReturnQuery;
use App\Settings\OrderDeskSettings;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list of returns (RT-21): filters by state, reason, period and «деньги не возвращены».
 */
final class OrderReturnsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['order:id,number', 'refundPayment']))
            ->columns([
                TextColumn::make('number')->label(__('returns.fields.number'))->searchable(),
                TextColumn::make('created_at')->label(__('returns.fields.created_at'))->dateTime('d.m.Y'),
                TextColumn::make('posted_at')->label(__('returns.fields.posted_at'))->dateTime('d.m.Y')->placeholder('—'),
                TextColumn::make('order.number')->label(__('returns.fields.order'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('order', fn (Builder $order) => $order->where('number', 'like', '%'.str_replace(['%', '_'], '', $search).'%'))),
                TextColumn::make('reason')->label(__('returns.fields.reason'))->formatStateUsing(fn (OrderReturn $record): string => $record->reason->label()),
                TextColumn::make('status')->label(__('returns.fields.status'))->badge()
                    ->formatStateUsing(fn (OrderReturn $record): string => $record->status->label())
                    ->color(fn (OrderReturn $record): string => ['draft' => 'gray', 'posted' => 'success', 'cancelled' => 'danger'][$record->status->value]),
                TextColumn::make('refund_amount')->label(__('returns.fields.refund_amount'))->alignEnd()
                    ->formatStateUsing(fn (string $state): string => ReturnPresenter::money($state)),
                TextColumn::make('money')->label(__('returns.fields.money'))
                    ->state(fn (OrderReturn $record): ?string => $record->status === StockDocumentStatus::Posted ? ReturnPresenter::refundState($record) : null)
                    ->placeholder('—')
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->payments_enabled),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('returns.fields.status'))->options(StockDocumentStatus::options()),
                SelectFilter::make('reason')->label(__('returns.fields.reason'))->options(ReturnReason::options()),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('returns.filters.from')),
                        DatePicker::make('until')->label(__('returns.filters.until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => ReturnQuery::apply($query, ['from' => $data['from'] ?? null, 'until' => $data['until'] ?? null])),
                Filter::make('unpaid')
                    ->label(__('returns.filters.unpaid'))
                    ->toggle()
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->payments_enabled)
                    ->query(fn (Builder $query, array $data): Builder => ReturnQuery::apply($query, ['unpaid' => (bool) ($data['isActive'] ?? false) && app(OrderDeskSettings::class)->payments_enabled])),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }
}
