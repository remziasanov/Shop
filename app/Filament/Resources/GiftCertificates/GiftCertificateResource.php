<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificates;

use App\Enums\CertificateBasis;
use App\Enums\GiftCertificateStatus;
use App\Filament\Resources\GiftCertificates\Pages\ListGiftCertificates;
use App\Filament\Resources\GiftCertificates\Pages\ViewGiftCertificate;
use App\Filament\Resources\GiftCertificates\RelationManagers\OrdersRelationManager;
use App\Filament\Resources\GiftCertificates\RelationManagers\TransactionsRelationManager;
use App\Filament\Resources\GiftCertificates\Support\CertificateActions;
use App\Filament\Support\EmptyState;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateBatch;
use App\Support\Money;
use App\Support\PiiMask;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * «Сертификаты» (GC-28, GC-29): list and card without codes (`code_encrypted` is never selected). Issue and the staff
 * actions are actions, never a form of the model. Exists while the switch is on or a certificate was issued.
 */
class GiftCertificateResource extends Resource
{
    protected static ?string $model = GiftCertificate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?string $slug = 'certificates';

    protected static ?int $navigationSort = 40;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('certificates.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('certificates.plural');
    }

    public static function getEloquentQuery(): Builder
    {
        // Never the code columns (NF-153).
        return parent::getEloquentQuery()->select(array_map(fn (string $column): string => 'gift_certificates.'.$column, GiftCertificate::LISTED));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function money(?string $value): string
    {
        return $value === null ? '—' : Money::format(Money::fromRubles($value));
    }

    public static function statusColor(GiftCertificateStatus $status): string
    {
        return match ($status) {
            GiftCertificateStatus::Active => 'success',
            GiftCertificateStatus::Blocked => 'warning',
            GiftCertificateStatus::Voided => 'danger',
            GiftCertificateStatus::Used, GiftCertificateStatus::Expired => 'gray',
        };
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('certificates.view.main'))->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('number')->label(__('certificates.fields.number'))->weight('bold'),
                TextEntry::make('code_tail')->label(__('certificates.fields.code'))->formatStateUsing(fn (GiftCertificate $record): string => $record->maskedCode()),
                TextEntry::make('status')->label(__('certificates.fields.status'))->badge()
                    ->color(fn (GiftCertificateStatus $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (GiftCertificateStatus $state): string => $state->label()),
                TextEntry::make('balance')->label(__('certificates.fields.balance'))->weight('bold')->formatStateUsing(fn (string $state): string => self::money($state)),
                TextEntry::make('initial_amount')->label(__('certificates.fields.initial'))->formatStateUsing(fn (string $state): string => self::money($state)),
                TextEntry::make('expires_at')->label(__('certificates.fields.expires'))->dateTime('d.m.Y')->placeholder(__('certificates.check.no_expiry')),
                TextEntry::make('basis')->label(__('certificates.fields.basis'))->formatStateUsing(fn (CertificateBasis $state): string => $state->label()),
                TextEntry::make('reason')->label(__('certificates.fields.reason')),
                TextEntry::make('sale_amount')->label(__('certificates.fields.sale_amount'))->formatStateUsing(fn (?string $state): string => self::money($state))->placeholder('—'),
                TextEntry::make('sale_document')->label(__('certificates.fields.sale_document'))->placeholder('—'),
                TextEntry::make('customer.name')->label(__('certificates.fields.customer'))->placeholder(__('certificates.view.bearer')),
                TextEntry::make('recipient_name')->label(__('certificates.fields.recipient_name'))->placeholder('—'),
                TextEntry::make('recipient_email')->label(__('certificates.fields.recipient_email'))->placeholder('—'),
                TextEntry::make('message')->label(__('certificates.fields.message'))->placeholder('—'),
                TextEntry::make('sent')->label(__('certificates.sending.field'))->placeholder('—')
                    ->state(fn (GiftCertificate $record): ?string => $record->sent_at === null ? null : __('certificates.sending.value', [
                        'date' => $record->sent_at->format('d.m.Y H:i'),
                        'email' => Gate::allows('reveal', $record) ? (string) $record->sent_email : PiiMask::email($record->sent_email),
                    ])),
                TextEntry::make('batch.name')->label(__('certificates.fields.batch'))->placeholder('—'),
                TextEntry::make('issuer.name')->label(__('certificates.fields.issued_by'))->placeholder('—'),
                TextEntry::make('created_at')->label(__('certificates.fields.issued_at'))->dateTime('d.m.Y H:i'),
                TextEntry::make('last_used_at')->label(__('certificates.fields.used_at'))->dateTime('d.m.Y H:i')->placeholder('—'),
                TextEntry::make('blocked_reason')->label(__('certificates.fields.blocked_reason'))->placeholder('—')
                    ->visible(fn (GiftCertificate $record): bool => $record->status === GiftCertificateStatus::Blocked),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'gift_certificates', [CertificateActions::issue()])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['customer:id,name', 'batch:id,name', 'issuer:id,name']))
            ->columns([
                TextColumn::make('number')->label(__('certificates.fields.number'))->searchable()->sortable(),
                TextColumn::make('code_tail')->label(__('certificates.fields.code'))->searchable()->formatStateUsing(fn (GiftCertificate $record): string => $record->maskedCode()),
                TextColumn::make('initial_amount')->label(__('certificates.fields.initial'))->formatStateUsing(fn (string $state): string => self::money($state))->sortable(),
                TextColumn::make('balance')->label(__('certificates.fields.balance'))->formatStateUsing(fn (string $state): string => self::money($state))->sortable(),
                TextColumn::make('status')->label(__('certificates.fields.status'))->badge()
                    ->color(fn (GiftCertificateStatus $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (GiftCertificateStatus $state): string => $state->label()),
                TextColumn::make('expires_at')->label(__('certificates.fields.expires'))->date('d.m.Y')->placeholder(__('certificates.check.no_expiry'))->sortable(),
                TextColumn::make('basis')->label(__('certificates.fields.basis'))->formatStateUsing(fn (CertificateBasis $state): string => $state->label())->toggleable(),
                TextColumn::make('recipient_name')->label(__('certificates.fields.holder'))->searchable(query: fn (Builder $query, string $search): Builder => $query
                    ->where(fn (Builder $inner): Builder => $inner->where('recipient_name', 'like', '%'.$search.'%')->orWhere('recipient_email', 'like', '%'.$search.'%')))
                    ->state(fn (GiftCertificate $record): ?string => $record->customer !== null ? $record->customer->name : $record->recipient_name)->placeholder('—'),
                TextColumn::make('batch.name')->label(__('certificates.fields.batch'))->placeholder('—')->toggleable(),
                TextColumn::make('issuer.name')->label(__('certificates.fields.issued_by'))->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label(__('certificates.fields.issued_at'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('last_used_at')->label(__('certificates.fields.used_at'))->dateTime('d.m.Y H:i')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('certificates.fields.status'))->options(GiftCertificateStatus::options()),
                SelectFilter::make('basis')->label(__('certificates.fields.basis'))->options(CertificateBasis::options()),
                SelectFilter::make('batch_id')->label(__('certificates.fields.batch'))
                    ->options(fn (): array => GiftCertificateBatch::query()->orderByDesc('id')->limit(100)->pluck('name', 'id')->all()),
                Filter::make('expiring')->label(__('certificates.filters.expiring'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('status', GiftCertificateStatus::Active->value)
                        ->whereBetween('expires_at', [now(), now()->addDays(30)])),
                Filter::make('with_balance')->label(__('certificates.filters.with_balance'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('balance', '>', 0)),
                Filter::make('issued')->schema([
                    DatePicker::make('from')->label(__('certificates.filters.issued_from')),
                    DatePicker::make('until')->label(__('certificates.filters.issued_until')),
                ])->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['from'] ?? null, fn (Builder $inner, string $date): Builder => $inner->where('created_at', '>=', CarbonImmutable::parse($date)->startOfDay()))
                    ->when($data['until'] ?? null, fn (Builder $inner, string $date): Builder => $inner->where('created_at', '<=', CarbonImmutable::parse($date)->endOfDay()))),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc')
            ->recordUrl(fn (GiftCertificate $record): string => self::getUrl('view', ['record' => $record]));
    }

    public static function getRelations(): array
    {
        return [
            TransactionsRelationManager::class,
            OrdersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGiftCertificates::route('/'),
            'view' => ViewGiftCertificate::route('/{record}'),
        ];
    }
}
