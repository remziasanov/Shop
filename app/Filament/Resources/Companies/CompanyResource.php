<?php

declare(strict_types=1);

namespace App\Filament\Resources\Companies;

use App\Enums\CompanyMemberStatus;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Companies\RelationManagers\OrdersRelationManager;
use App\Filament\Support\CreditControls;
use App\Models\CustomerCompany;
use App\Models\PriceList;
use App\Services\Pricing\ContractPrices;
use App\Settings\B2bSettings;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * CO-09: «Компании» next to the customers. Needs `companies.view`; changes need `companies.update`.
 */
class CompanyResource extends Resource
{
    protected static ?string $model = CustomerCompany::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'companies';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice;

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('b2b.companies.admin.plural');
    }

    public static function getModelLabel(): string
    {
        return __('b2b.companies.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('b2b.companies.admin.plural');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('b2b.companies.requisites'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('name')->label(__('account.company.fields.name'))->weight('bold'),
                    TextEntry::make('inn')->label(__('account.company.fields.inn'))->copyable()->placeholder('—'),
                    TextEntry::make('kpp')->label(__('account.company.fields.kpp'))->placeholder('—'),
                    TextEntry::make('ogrn')->label(__('account.company.fields.ogrn'))->placeholder('—'),
                    TextEntry::make('legal_address')->label(__('account.company.fields.legal_address'))->placeholder('—')->columnSpan(['default' => 1, 'md' => 2]),
                    TextEntry::make('inn_warning')
                        ->hiddenLabel()
                        ->color('warning')
                        ->state(__('b2b.companies.admin.inn_elsewhere'))
                        ->visible(fn (CustomerCompany $record): bool => self::innElsewhere($record))
                        ->columnSpanFull(),
                ]),
            Section::make(__('b2b.companies.admin.terms'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('customer.name')->label(__('b2b.companies.admin.primary'))->placeholder('—'),
                    TextEntry::make('group.name')->label(__('b2b.companies.admin.group'))->placeholder(__('b2b.companies.admin.group_of_manager')),
                    // CP-02: only while contract prices are on.
                    TextEntry::make('price_list')
                        ->label(__('b2b.price_lists.fields.price_list'))
                        ->state(fn (CustomerCompany $record): string => $record->price_list_id === null
                            ? __('b2b.price_lists.none_assigned') : (string) PriceList::query()->whereKey($record->price_list_id)->value('name'))
                        ->visible(fn (): bool => app(ContractPrices::class)->enabled() && app(B2bSettings::class)->companies_enabled),
                    TextEntry::make('is_blocked')
                        ->label(__('b2b.companies.admin.state'))
                        ->badge()
                        ->color(fn (CustomerCompany $record): string => $record->is_blocked ? 'danger' : ($record->archived_at !== null ? 'gray' : 'success'))
                        ->state(fn (CustomerCompany $record): string => self::state($record)),
                    TextEntry::make('blocked_reason')->label(__('b2b.companies.admin.blocked_reason'))
                        ->visible(fn (CustomerCompany $record): bool => $record->is_blocked && $record->blocked_reason !== null)->columnSpanFull(),
                ]),
            CreditControls::section(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('b2b.companies.admin.empty_list'))
            ->columns([
                TextColumn::make('name')->label(__('account.company.fields.name'))->searchable()->sortable()->wrap(),
                TextColumn::make('inn')->label(__('account.company.fields.inn'))->searchable()->placeholder('—'),
                TextColumn::make('customer.name')->label(__('b2b.companies.admin.primary'))->placeholder('—'),
                TextColumn::make('members_count')->label(__('b2b.companies.members'))
                    ->counts(['members' => fn (Builder $query) => $query->where('status', CompanyMemberStatus::Active->value)]),
                TextColumn::make('state')->label(__('b2b.companies.admin.state'))->badge()
                    ->state(fn (CustomerCompany $record): string => self::state($record))
                    ->color(fn (CustomerCompany $record): string => $record->is_blocked ? 'danger' : ($record->archived_at !== null ? 'gray' : 'success')),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('customer:id,name'))
            ->filters([
                Filter::make('pending')->label(__('b2b.companies.admin.pending'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('members', fn (Builder $member) => $member->where('status', CompanyMemberStatus::PendingApproval->value))),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [MembersRelationManager::class, OrdersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompanies::route('/'),
            'view' => ViewCompany::route('/{record}'),
        ];
    }

    private static function state(CustomerCompany $company): string
    {
        return match (true) {
            $company->is_blocked => __('b2b.companies.blocked'),
            $company->archived_at !== null => __('b2b.companies.in_archive'),
            default => __('b2b.companies.admin.active'),
        };
    }

    /** CO-03: the same INN at the company of somebody else. */
    private static function innElsewhere(CustomerCompany $company): bool
    {
        return $company->inn !== '' && CustomerCompany::query()->where('inn', $company->inn)->where('id', '!=', $company->id)
            ->where(fn (Builder $query) => $query->whereNull('customer_id')->orWhere('customer_id', '!=', (int) $company->customer_id))->exists();
    }
}
