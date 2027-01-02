<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\CreditAccount;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\User;
use App\Services\B2b\Credit\CreditAccounts;
use App\Services\B2b\Credit\CreditFigures;
use App\Services\B2b\Credit\CreditService;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;

/**
 * CR-08: the block «Отсрочка» of a customer card and of a company card. The service checks `credit.manage` again.
 */
final class CreditControls
{
    public static function enabled(): bool
    {
        return app(CreditService::class)->enabled();
    }

    public static function mayView(): bool
    {
        $permissions = app(PermissionService::class);

        return self::enabled() && ($permissions->allowsCurrent('credit.view') || $permissions->allowsCurrent('credit.manage'));
    }

    public static function mayManage(): bool
    {
        return self::enabled() && app(PermissionService::class)->allowsCurrent('credit.manage');
    }

    public static function section(): Section
    {
        return Section::make(__('b2b.credit.title'))
            ->columns(['default' => 1, 'md' => 3])
            // CR-02: the terms of a company exist for staff only while companies are on.
            ->visible(fn (Customer|CustomerCompany $record): bool => self::mayView()
                && ($record instanceof Customer || app(B2bSettings::class)->companies_enabled))
            ->schema([
                self::entry('credit_limit', 'limit', fn (CreditAccount $account): string => Money::format(Money::fromRubles($account->credit_limit))),
                self::entry('credit_term', 'term', fn (CreditAccount $account): string => (string) $account->term_days),
                self::entry('credit_active', 'active', fn (CreditAccount $account): string => __($account->is_active ? 'b2b.credit.yes' : 'b2b.credit.no')),
                self::entry('credit_debt', 'used', fn (CreditAccount $account): string => Money::format(self::figures($account)->debt)),
                self::entry('credit_available', 'available', fn (CreditAccount $account): string => Money::format($account->is_active
                    ? self::figures($account)->available(Money::fromRubles($account->credit_limit)) : 0)),
                self::entry('credit_overdue', 'overdue', fn (CreditAccount $account): string => Money::format(self::figures($account)->overdue)),
                self::entry('credit_note', 'note', fn (CreditAccount $account): string => (string) $account->note)->columnSpanFull()->placeholder('—'),
            ]);
    }

    /**
     * @param  Closure(): (Customer|CustomerCompany)  $owner
     */
    public static function action(Closure $owner): Action
    {
        return Action::make('credit_terms')
            ->label(__('b2b.credit.edit'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->visible(fn (): bool => self::mayManage()
                && ($owner() instanceof Customer ? $owner()->anonymized_at === null : app(B2bSettings::class)->companies_enabled))
            ->fillForm(function () use ($owner): array {
                $account = CreditAccounts::find($owner());

                return ['credit_limit' => $account->credit_limit ?? '0.00', 'term_days' => $account->term_days ?? 14,
                    'is_active' => $account->is_active ?? true, 'note' => $account?->note];
            })
            ->schema([
                TextInput::make('credit_limit')->label(__('b2b.credit.limit'))->helperText(__('b2b.credit.hints.credit_limit'))->numeric()->minValue(0)->step('0.01')->suffix('₽')->required(),
                TextInput::make('term_days')->label(__('b2b.credit.term'))->helperText(__('b2b.credit.hints.term_days'))->integer()->minValue(1)->maxValue(365)->required(),
                Toggle::make('is_active')->label(__('b2b.credit.active'))->helperText(__('b2b.credit.hints.is_active')),
                Textarea::make('note')->label(__('b2b.credit.note'))->helperText(__('b2b.credit.hints.note'))->maxLength(1000)->rows(2),
            ])
            ->action(function (array $data) use ($owner): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                app(CreditAccounts::class)->save($actor, $owner(), $data);
                Notification::make()->success()->title(__('b2b.credit.saved'))->send();
            });
    }

    private static function entry(string $name, string $label, Closure $value): TextEntry
    {
        return TextEntry::make($name)
            ->label(__('b2b.credit.'.$label))
            ->state(function (Customer|CustomerCompany $record) use ($value): string {
                $account = CreditAccounts::find($record);

                return $account === null ? __('b2b.credit.none') : $value($account);
            });
    }

    private static function figures(CreditAccount $account): CreditFigures
    {
        return app(CreditService::class)->figures($account);
    }
}
