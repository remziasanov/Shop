<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Tables;

use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Models\Mailing;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

final class MailingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('mailings.fields.name'))->searchable(),
                TextColumn::make('code')->label(__('mailings.fields.code'))->searchable(),
                TextColumn::make('channels')->label(__('mailings.fields.channels'))
                    ->state(fn (Mailing $record): string => implode(', ', array_map(fn (string $value): string => MarketingChannel::from($value)->label(), $record->channels))),
                TextColumn::make('status')->label(__('mailings.fields.status'))->badge()->formatStateUsing(fn (MailingStatus $state): string => $state->label()),
                TextColumn::make('recipients_count')->label(__('mailings.fields.recipients')),
                TextColumn::make('started_at')->label(__('mailings.fields.started_at'))->dateTime('d.m.Y H:i')->placeholder('—'),
            ])
            ->filters([SelectFilter::make('status')->label(__('mailings.fields.status'))->options(MailingStatus::options())])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }
}
