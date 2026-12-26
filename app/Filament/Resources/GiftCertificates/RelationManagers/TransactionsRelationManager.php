<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificates\RelationManagers;

use App\Enums\CertificateOperation;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\GiftCertificateTransaction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * GC-29: the journal of a certificate, 50 rows a page.
 */
class TransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('certificates.view.journal');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['order:id,number', 'orderReturn:id,number', 'user:id,name']))
            ->columns([
                TextColumn::make('created_at')->label(__('certificates.journal.date'))->dateTime('d.m.Y H:i'),
                TextColumn::make('kind')->label(__('certificates.journal.kind'))->formatStateUsing(fn (CertificateOperation $state): string => $state->label()),
                TextColumn::make('amount')->label(__('certificates.journal.amount'))->formatStateUsing(fn (string $state): string => GiftCertificateResource::money($state)),
                TextColumn::make('balance_after')->label(__('certificates.journal.balance_after'))->formatStateUsing(fn (string $state): string => GiftCertificateResource::money($state)),
                TextColumn::make('order.number')->label(__('certificates.journal.order'))->placeholder('—')
                    ->url(fn (GiftCertificateTransaction $record): ?string => $record->order !== null && OrderResource::canView($record->order) ? OrderResource::getUrl('view', ['record' => $record->order]) : null),
                TextColumn::make('orderReturn.number')->label(__('certificates.journal.return'))->placeholder('—')
                    ->url(fn (GiftCertificateTransaction $record): ?string => $record->orderReturn !== null && OrderReturnResource::canView($record->orderReturn) ? OrderReturnResource::getUrl('view', ['record' => $record->orderReturn]) : null),
                TextColumn::make('user.name')->label(__('certificates.journal.user'))->placeholder('—'),
                TextColumn::make('comment')->label(__('certificates.journal.comment'))->placeholder('—')->wrap(),
            ])
            ->defaultSort('id', 'desc')
            ->paginationPageOptions([50])
            ->defaultPaginationPageOption(50);
    }
}
