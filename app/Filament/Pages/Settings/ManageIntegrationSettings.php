<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\ApiJournalMode;
use App\Enums\ExchangeOrdersBundles;
use App\Enums\ExchangeOrdersDocumentTotal;
use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeOrdersSchedule;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SignInIpMode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Concerns\ShowsStage36Functions;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\IntegrationSettingsWriter;
use App\Settings\IntegrationSettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Интеграции» (TZ 46.10, NF-173). All checks are in {@see IntegrationSettingsWriter}; the page only collects the values.
 */
class ManageIntegrationSettings extends SettingsPage
{
    use AdminOnlySettingsPage;
    use ShowsStage36Functions;

    protected static string $settings = IntegrationSettings::class;

    protected static string $translationKey = 'integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 89;

    public function form(Schema $schema): Schema
    {
        $settings = app(IntegrationSettings::class);

        return $schema->components([
            Tabs::make('integrations')->tabs([
                Tab::make(__('integrations.tabs.webhooks'))->schema([
                    // NF-173: what the function still lacks.
                    $this->stateLine($settings->webhooks_enabled, WebhookEndpoint::query()->where('is_active', true)->whereNull('disabled_at')->exists() ? [] : [__('integrations.state.no_endpoints')]),
                    $this->functionToggle('webhooks_enabled', 'integrations'),
                    TextInput::make('webhook_disable_after_hours')->label(__('integrations.settings.webhook_disable_after_hours'))->integer()->minValue(1)->maxValue(720)->required(),
                    TextInput::make('webhook_journal_days')->label(__('integrations.settings.webhook_journal_days'))->integer()->minValue(1)->maxValue(365)->required(),
                ]),
                Tab::make(__('integrations.tabs.api'))->schema([
                    $this->stateLine($settings->api_enabled),
                    $this->functionToggle('api_enabled', 'integrations'),
                    Select::make('api_token_days')->label(__('integrations.settings.api_token_days'))->helperText(__('integrations.hints.api_token_days'))->options(collect(IntegrationSettingsWriter::API_TOKEN_DAYS)->mapWithKeys(fn (int $days): array => [$days => __('integrations.options.api_token_days.'.$days)])->all())->selectablePlaceholder(false)->required(),
                    TextInput::make('api_rate_per_minute')->label(__('integrations.settings.api_rate_per_minute'))->integer()->minValue(2)->maxValue(600)->required(),
                    TextInput::make('api_max_price_change_percent')->label(__('integrations.settings.api_max_price_change_percent'))->integer()->minValue(0)->maxValue(1000)->required()->helperText(__('integrations.hints.api_max_price_change_percent')),
                    Select::make('api_journal')->label(__('integrations.settings.api_journal'))->helperText(__('integrations.hints.api_journal'))->options(collect(ApiJournalMode::cases())->mapWithKeys(fn (ApiJournalMode $case): array => [$case->value => __('integrations.options.api_journal.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    TextInput::make('api_journal_days')->label(__('integrations.settings.api_journal_days'))->integer()->minValue(1)->maxValue(365)->required(),
                    Select::make('api_ip_mode')->label(__('integrations.settings.api_ip_mode'))->helperText(__('integrations.hints.api_ip_mode'))->options(collect(SignInIpMode::cases())->mapWithKeys(fn (SignInIpMode $case): array => [$case->value => __('integrations.options.api_ip_mode.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                ]),
                Tab::make(__('integrations.tabs.exchange'))->schema([
                    $this->stateLine($settings->exchange_enabled, $settings->integrations_policy_ack ? [] : [__('integrations.state.no_policy')]),
                    $this->functionToggle('exchange_enabled', 'integrations'),
                    $this->functionToggle('exchange_import_enabled', 'integrations'),
                    TextInput::make('exchange_max_mb')->label(__('integrations.settings.exchange_max_mb'))->integer()->minValue(1)->maxValue(200)->required(),
                    TextInput::make('exchange_max_unpacked_mb')->label(__('integrations.settings.exchange_max_unpacked_mb'))->integer()->minValue(1)->maxValue(1000)->required(),
                    TextInput::make('exchange_max_rows')->label(__('integrations.settings.exchange_max_rows'))->integer()->minValue(100)->maxValue(200000)->required(),
                    TextInput::make('exchange_max_error_percent')->label(__('integrations.settings.exchange_max_error_percent'))->integer()->minValue(0)->maxValue(100)->required(),
                    TextInput::make('exchange_max_zero_percent')->label(__('integrations.settings.exchange_max_zero_percent'))->integer()->minValue(0)->maxValue(100)->required(),
                    TextInput::make('exchange_max_price_change_percent')->label(__('integrations.settings.exchange_max_price_change_percent'))->integer()->minValue(0)->maxValue(1000)->required(),
                    $this->functionToggle('exchange_orders_enabled', 'integrations'),
                    Select::make('exchange_orders_format')->label(__('integrations.settings.exchange_orders_format'))->helperText(__('integrations.hints.exchange_orders_format'))->options(collect(ExchangeOrdersFormat::cases())->mapWithKeys(fn (ExchangeOrdersFormat $case): array => [$case->value => __('integrations.options.exchange_orders_format.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    Select::make('exchange_orders_types')->label(__('integrations.settings.exchange_orders_types'))->helperText(__('integrations.hints.exchange_orders_types'))->multiple()->options(OrderType::options()),
                    Select::make('exchange_orders_statuses')->label(__('integrations.settings.exchange_orders_statuses'))->helperText(__('integrations.hints.exchange_orders_statuses'))->multiple()->options(OrderStatus::options()),
                    Toggle::make('exchange_orders_contacts')->label(__('integrations.settings.exchange_orders_contacts'))->helperText(__('integrations.hints.exchange_orders_contacts')),
                    Select::make('exchange_orders_bundles')->label(__('integrations.settings.exchange_orders_bundles'))->helperText(__('integrations.hints.exchange_orders_bundles'))->options(collect(ExchangeOrdersBundles::cases())->mapWithKeys(fn (ExchangeOrdersBundles $case): array => [$case->value => __('integrations.options.exchange_orders_bundles.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    Select::make('exchange_orders_document_total')->label(__('integrations.settings.exchange_orders_document_total'))->options(collect(ExchangeOrdersDocumentTotal::cases())->mapWithKeys(fn (ExchangeOrdersDocumentTotal $case): array => [$case->value => __('integrations.options.exchange_orders_document_total.'.$case->value)])->all())->selectablePlaceholder(false)->required()->helperText(__('integrations.hints.exchange_orders_document_total')),
                    Select::make('exchange_orders_schedule')->label(__('integrations.settings.exchange_orders_schedule'))->helperText(__('integrations.hints.exchange_orders_schedule'))->options(collect(ExchangeOrdersSchedule::cases())->mapWithKeys(fn (ExchangeOrdersSchedule $case): array => [$case->value => __('integrations.options.exchange_orders_schedule.'.$case->value)])->all())->selectablePlaceholder(false)->required(),
                    TextInput::make('exchange_orders_keep')->label(__('integrations.settings.exchange_orders_keep'))->integer()->minValue(1)->maxValue(100)->required(),
                    TextInput::make('exchange_notify_after')->label(__('integrations.settings.exchange_notify_after'))->integer()->minValue(1)->maxValue(20)->required(),
                    TextInput::make('exchange_journal_days')->label(__('integrations.settings.exchange_journal_days'))->integer()->minValue(1)->maxValue(365)->required(),
                ]),
                Tab::make(__('integrations.tabs.automation'))->schema([
                    $this->stateLine($settings->tags_enabled || $settings->automation_enabled),
                    $this->functionToggle('tags_enabled', 'integrations'),
                    $this->functionToggle('automation_enabled', 'integrations'),
                    TextInput::make('automation_hourly_cap')->label(__('integrations.settings.automation_hourly_cap'))->integer()->minValue(1)->maxValue(10000)->required(),
                    TextInput::make('automation_journal_days')->label(__('integrations.settings.automation_journal_days'))->integer()->minValue(1)->maxValue(365)->required(),
                ]),
                Tab::make(__('integrations.tabs.privacy'))->schema([
                    Toggle::make('integrations_policy_ack')->label(__('integrations.settings.integrations_policy_ack'))->helperText(__('integrations.hints.integrations_policy_ack')),
                    Text::make(__('integrations.policy_paragraph')),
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

        app(IntegrationSettingsWriter::class)->save($actor, $this->form->getState());

        Notification::make()->success()->title((string) $this->getSavedNotificationTitle())->send();
    }
}
