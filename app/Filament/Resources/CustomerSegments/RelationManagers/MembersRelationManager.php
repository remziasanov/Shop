<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\RelationManagers;

use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Models\User;
use App\Services\Segments\SegmentQuery;
use App\Services\Segments\SegmentService;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tab «Покупатели» of a segment (SG-08): the current build, 25 rows a page, at most 6 queries without the total. Needs
 * `customers.view`; the check is repeated on every request of the component.
 */
class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(SegmentService::class)->allows($user, 'segments.view')
            && app(PermissionService::class)->allows($user, 'customers.view');
    }

    public function booted(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), (string) $this->pageClass), 403);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('segments.members.title');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => SegmentQuery::eligible($query)->with(['group', 'stat']))
            ->columns([
                TextColumn::make('name')->label(__('segments.members.name'))->weight('bold')
                    ->url(fn (Customer $record): string => CustomerResource::getUrl('view', ['record' => $record])),
                TextColumn::make('email')->label(__('segments.members.email'))->copyable(),
                TextColumn::make('phone')->label(__('segments.members.phone'))->placeholder('—'),
                TextColumn::make('group.name')->label(__('segments.members.group'))->badge()->color('gray'),
                TextColumn::make('stat.orders_count')->label(__('segments.members.orders'))->placeholder('0'),
                TextColumn::make('total')->label(__('segments.members.total'))
                    ->state(fn (Customer $record): string => Money::format($record->stat === null ? 0 : $record->stat->orders_total)),
                TextColumn::make('stat.last_order_at')->label(__('segments.members.last_order'))->dateTime('d.m.Y')->placeholder('—'),
                TextColumn::make('consent')->label(__('segments.members.consent'))->placeholder('—')
                    ->state(fn (Customer $record): string => implode(', ', array_filter([
                        $record->marketing_email_at !== null ? __('consent.admin.filter_email') : null,
                        $record->marketing_telegram_at !== null ? __('consent.admin.filter_telegram') : null,
                    ]))),
            ])
            ->defaultSort('customers.id', 'desc')
            ->paginationMode(PaginationMode::Simple)
            ->paginationPageOptions([25]);
    }
}
