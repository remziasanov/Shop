<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\CompanyGroupSource;
use App\Enums\CompanyPointsMode;
use App\Enums\ContractPriceMode;
use App\Enums\CreditDueFrom;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Concerns\ShowsStage36Functions;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\B2b\B2bSettingsWriter;
use App\Settings\B2bSettings;
use App\Settings\OrderDeskSettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «B2B» (TZ 46.10, NF-173). All checks are in {@see B2bSettingsWriter}; the page only collects the values.
 */
class ManageB2bSettings extends SettingsPage
{
    use AdminOnlySettingsPage;
    use ShowsStage36Functions;

    protected static string $settings = B2bSettings::class;

    protected static string $translationKey = 'b2b';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 89;

    public function form(Schema $schema): Schema
    {
        $settings = app(B2bSettings::class);

        return $schema->components([
            Tabs::make('b2b')->tabs([
                Tab::make(__('b2b.tabs.contract_prices'))->schema([
                    $this->stateLine($settings->contract_prices_enabled),
                    $this->functionToggle('contract_prices_enabled', 'b2b'),
                    Select::make('contract_price_mode')->label(__('b2b.settings.contract_price_mode'))->helperText(__('b2b.hints.contract_price_mode'))->options(collect(ContractPriceMode::cases())->mapWithKeys(fn (ContractPriceMode $case): array => [$case->value => __('b2b.options.contract_price_mode.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    TextInput::make('contract_expiry_notice_days')->label(__('b2b.settings.contract_expiry_notice_days'))->integer()->minValue(0)->maxValue(365)->required(),
                ]),
                Tab::make(__('b2b.tabs.companies'))->schema([
                    $this->stateLine($settings->companies_enabled),
                    $this->functionToggle('companies_enabled', 'b2b'),
                    TextInput::make('companies_per_customer')->label(__('b2b.settings.companies_per_customer'))->integer()->minValue(1)->maxValue(50)->required(),
                    TextInput::make('company_members_max')->label(__('b2b.settings.company_members_max'))->integer()->minValue(1)->maxValue(200)->required(),
                    Select::make('company_group_source')->label(__('b2b.settings.company_group_source'))->helperText(__('b2b.hints.company_group_source'))->options(collect(CompanyGroupSource::cases())->mapWithKeys(fn (CompanyGroupSource $case): array => [$case->value => __('b2b.options.company_group_source.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    Select::make('company_points')->label(__('b2b.settings.company_points'))->helperText(__('b2b.hints.company_points'))->options(collect(CompanyPointsMode::cases())->mapWithKeys(fn (CompanyPointsMode $case): array => [$case->value => __('b2b.options.company_points.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    Toggle::make('company_order_limit_manual')->label(__('b2b.settings.company_order_limit_manual'))->helperText(__('b2b.hints.company_order_limit_manual')),
                    Toggle::make('company_invites_need_approval')->label(__('b2b.settings.company_invites_need_approval'))->helperText(__('b2b.hints.company_invites_need_approval')),
                    TextInput::make('company_invites_per_day')->label(__('b2b.settings.company_invites_per_day'))->integer()->minValue(1)->maxValue(10000)->required(),
                ]),
                Tab::make(__('b2b.tabs.credit'))->schema([
                    $this->stateLine($settings->credit_enabled, app(OrderDeskSettings::class)->payments_enabled ? [] : [__('b2b.errors.payments_required')]),
                    $this->functionToggle('credit_enabled', 'b2b'),
                    Select::make('credit_due_from')->label(__('b2b.settings.credit_due_from'))->helperText(__('b2b.hints.credit_due_from'))->options(collect(CreditDueFrom::cases())->mapWithKeys(fn (CreditDueFrom $case): array => [$case->value => __('b2b.options.credit_due_from.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    Toggle::make('credit_block_overdue')->label(__('b2b.settings.credit_block_overdue'))->helperText(__('b2b.hints.credit_block_overdue')),
                    Toggle::make('credit_reminders')->label(__('b2b.settings.credit_reminders'))->helperText(__('b2b.hints.credit_reminders')),
                    TextInput::make('credit_remind_before_days')->label(__('b2b.settings.credit_remind_before_days'))->integer()->minValue(1)->maxValue(60)->required(),
                    Toggle::make('credit_staff_digest')->label(__('b2b.settings.credit_staff_digest'))->helperText(__('b2b.hints.credit_staff_digest')),
                ]),
                Tab::make(__('b2b.tabs.quick_order'))->schema([
                    $this->stateLine($settings->quick_order_enabled),
                    $this->functionToggle('quick_order_enabled', 'b2b'),
                    Select::make('quick_order_groups')->label(__('b2b.settings.quick_order_groups'))->helperText(__('b2b.hints.quick_order_groups'))->multiple()->options(fn (): array => CustomerGroup::query()->orderBy('name')->pluck('name', 'id')->all()),
                    Toggle::make('quick_order_guests')->label(__('b2b.settings.quick_order_guests'))->helperText(__('b2b.hints.quick_order_guests')),
                    Toggle::make('quick_order_in_header')->label(__('b2b.settings.quick_order_in_header'))->helperText(__('b2b.hints.quick_order_in_header')),
                    TextInput::make('quick_order_max_lines')->label(__('b2b.settings.quick_order_max_lines'))->integer()->minValue(1)->maxValue(1000)->required(),
                    TextInput::make('quick_order_file_rows')->label(__('b2b.settings.quick_order_file_rows'))->integer()->minValue(1)->maxValue(5000)->required(),
                    TextInput::make('quick_order_cart_lines')->label(__('b2b.settings.quick_order_cart_lines'))->integer()->minValue(1)->maxValue(1000)->required(),
                ]),
            ]),
        ])->columns(1);
    }

    /**
     * Saving goes through the writer: rights, ranges and the list of available functions are checked there.
     */
    public function save(): void
    {
        if (! $this->canEdit()) {
            abort(403);
        }

        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        app(B2bSettingsWriter::class)->save($actor, $this->form->getState());

        Notification::make()->success()->title((string) $this->getSavedNotificationTitle())->send();
    }
}
