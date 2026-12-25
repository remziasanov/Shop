<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketingMessages\Tables;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\MarketingMessage;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/**
 * Columns of the advertising log, shared by the log page and the customer card (ML-11). No addresses, no texts.
 */
final class MarketingMessagesTable
{
    public static function configure(Table $table, bool $withCustomer): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginationMode(PaginationMode::Simple)
            ->paginated([50])
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('kind')
                    ->label(__('reengagement.log.kind'))
                    ->formatStateUsing(fn (MarketingMessageKind $state): string => $state->label()),
                TextColumn::make('channel')
                    ->label(__('reengagement.log.channel'))
                    ->formatStateUsing(fn (MarketingChannel $state): string => $state->label()),
                ...($withCustomer ? [
                    TextColumn::make('customer_id')
                        ->label(__('reengagement.log.customer'))
                        // The name is for those who may see customers, others get the number only.
                        ->formatStateUsing(fn (MarketingMessage $record): string => $record->customer !== null && Gate::allows('view', $record->customer)
                            ? $record->customer->name
                            : __('reengagement.log.customer_number', ['id' => $record->customer_id]))
                        ->url(fn (MarketingMessage $record): ?string => $record->customer !== null && Gate::allows('view', $record->customer)
                            ? CustomerResource::getUrl('view', ['record' => $record->customer])
                            : null),
                ] : []),
                TextColumn::make('status')
                    ->label(__('reengagement.log.status'))
                    ->formatStateUsing(fn (MarketingMessageStatus $state): string => $state->label())
                    ->badge()
                    ->color(fn (MarketingMessageStatus $state): string => match ($state) {
                        MarketingMessageStatus::Sent => 'success',
                        MarketingMessageStatus::Failed, MarketingMessageStatus::Unknown => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('skip_reason')
                    ->label(__('reengagement.log.reason'))
                    ->formatStateUsing(fn (MarketingMessage $record): string => $record->skip_reason?->label() ?? '')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label(__('reengagement.log.time'))
                    ->state(fn (MarketingMessage $record) => $record->sent_at ?? $record->created_at)
                    ->dateTime('d.m.Y H:i'),
            ]);
    }
}
