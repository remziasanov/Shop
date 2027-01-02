<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\CreditControls;
use App\Filament\Support\EmptyState;
use App\Models\CreditAccount;
use App\Services\B2b\Credit\CreditDebt;
use App\Services\B2b\Credit\DebtsExport;
use App\Services\Users\PermissionService;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use UnitEnum;

/**
 * CR-08: «Задолженность»: the accounts with a debt, the overdue ones first. `credit.view`, while deferred payment is on.
 */
class Debts extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 32;

    protected static ?string $slug = 'debts';

    protected string $view = 'filament.pages.debts';

    public static function canAccess(): bool
    {
        return CreditControls::enabled() && app(PermissionService::class)->allowsCurrent('credit.view');
    }

    /** Every Livewire request needs the right (NF-82). */
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('b2b.credit.debts.title');
    }

    public function getTitle(): string
    {
        return __('b2b.credit.debts.title');
    }

    /**
     * The accounts that owe something, with their figures in kopecks.
     *
     * @return Builder<CreditAccount>
     */
    public static function debtors(): Builder
    {
        return CreditAccount::query()
            ->joinSub(app(CreditDebt::class)->perAccount(), 'sums', 'sums.credit_account_id', '=', 'credit_accounts.id')
            ->where('sums.debt', '>', 0)
            ->select(['credit_accounts.*', 'sums.debt', 'sums.overdue'])
            ->with(['customer:id,name', 'company:id,name']);
    }

    public function table(Table $table): Table
    {
        $money = fn (mixed $state): string => Money::format(CreditDebt::kopecks($state));

        return EmptyState::apply($table, 'debts')
            ->query(self::debtors())
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('sums.overdue')->orderByDesc('sums.debt')->orderBy('credit_accounts.id'))
            ->columns([
                TextColumn::make('owner')->label(__('b2b.credit.debts.owner'))->wrap()
                    ->state(fn (CreditAccount $record): string => self::ownerName($record))
                    // The card opens only for staff who may see it; `credit.view` alone gives the name.
                    ->url(fn (CreditAccount $record): ?string => match (true) {
                        $record->customer_company_id !== null => CompanyResource::canViewAny()
                            ? CompanyResource::getUrl('view', ['record' => $record->customer_company_id]) : null,
                        CustomerResource::canViewAny() => CustomerResource::getUrl('view', ['record' => $record->customer_id]),
                        default => null,
                    }),
                TextColumn::make('credit_limit')->label(__('b2b.credit.limit'))->alignEnd()
                    ->formatStateUsing(fn (string $state): string => Money::format(Money::fromRubles($state))),
                TextColumn::make('term_days')->label(__('b2b.credit.term'))->alignCenter(),
                TextColumn::make('debt')->label(__('b2b.credit.used'))->alignEnd()->formatStateUsing($money),
                TextColumn::make('available')->label(__('b2b.credit.available'))->alignEnd()
                    ->state(fn (CreditAccount $record): string => Money::format(self::available($record))),
                TextColumn::make('overdue')->label(__('b2b.credit.overdue'))->alignEnd()->formatStateUsing($money)
                    ->color(fn (mixed $state): ?string => CreditDebt::kopecks($state) > 0 ? 'danger' : null),
            ])
            ->recordActions([
                Action::make('orders')->label(__('b2b.credit.debts.orders'))->icon(Heroicon::OutlinedShoppingBag)
                    ->visible(fn (): bool => OrderResource::canViewAny())
                    ->url(fn (CreditAccount $record): string => OrderResource::getUrl('index', ['filters' => ['credit_account' => ['value' => $record->id]]])),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label(__('b2b.credit.debts.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->action(function (DebtsExport $export): BinaryFileResponse {
                    abort_unless(static::canAccess(), 403);
                    $path = (string) tempnam(sys_get_temp_dir(), 'debt');
                    $export->export(self::debtors()->orderByDesc('sums.overdue')->orderByDesc('sums.debt'), $path);

                    return response()->download($path, 'debts.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
                }),
        ];
    }

    public static function ownerName(CreditAccount $account): string
    {
        return $account->customer_company_id !== null
            ? __('b2b.credit.company', ['name' => $account->company->name ?? ''])
            : (string) ($account->customer->name ?? '');
    }

    public static function available(CreditAccount $account): int
    {
        return $account->is_active ? max(0, Money::fromRubles($account->credit_limit) - CreditDebt::kopecks($account->getAttribute('debt'))) : 0;
    }
}
