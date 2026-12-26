<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificates\RelationManagers;

use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * GC-29: the requests paid with this certificate; only for staff who may see requests.
 */
class OrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord) && OrderResource::canViewAny();
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('certificates.view.orders');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('certificates.journal.order'))
                    ->url(fn (Order $record): ?string => OrderResource::canView($record) ? OrderResource::getUrl('view', ['record' => $record]) : null),
                TextColumn::make('created_at')->label(__('certificates.journal.date'))->dateTime('d.m.Y H:i'),
                TextColumn::make('certificate_amount')->label(__('certificates.view.paid'))->formatStateUsing(fn (string $state): string => GiftCertificateResource::money($state)),
            ])
            ->defaultSort('id', 'desc');
    }
}
