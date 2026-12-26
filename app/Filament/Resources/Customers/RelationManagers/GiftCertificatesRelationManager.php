<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Enums\GiftCertificateStatus;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Models\GiftCertificate;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Block «Сертификаты» of a customer card (GC-29): the named certificates, without codes.
 */
class GiftCertificatesRelationManager extends RelationManager
{
    protected static string $relationship = 'giftCertificates';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('viewAny', GiftCertificate::class);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('certificates.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->select(array_map(fn (string $column): string => 'gift_certificates.'.$column, GiftCertificate::LISTED)))
            ->columns([
                TextColumn::make('number')->label(__('certificates.fields.number'))
                    ->url(fn (GiftCertificate $record): string => GiftCertificateResource::getUrl('view', ['record' => $record])),
                TextColumn::make('code_tail')->label(__('certificates.fields.code'))->formatStateUsing(fn (GiftCertificate $record): string => $record->maskedCode()),
                TextColumn::make('balance')->label(__('certificates.fields.balance'))->formatStateUsing(fn (string $state): string => GiftCertificateResource::money($state)),
                TextColumn::make('status')->label(__('certificates.fields.status'))->badge()
                    ->color(fn (GiftCertificateStatus $state): string => GiftCertificateResource::statusColor($state))
                    ->formatStateUsing(fn (GiftCertificateStatus $state): string => $state->label()),
                TextColumn::make('expires_at')->label(__('certificates.fields.expires'))->date('d.m.Y')->placeholder(__('certificates.check.no_expiry')),
            ])
            ->defaultSort('id', 'desc');
    }
}
