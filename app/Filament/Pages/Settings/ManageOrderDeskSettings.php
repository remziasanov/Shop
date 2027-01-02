<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\ReportSaleMode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\OrderDesk\ManagerTab;
use App\Filament\Pages\Settings\Sections\OrderDesk\ManualOrderTab;
use App\Filament\Pages\Settings\Sections\OrderDesk\PaymentTab;
use App\Filament\Pages\Settings\Sections\OrderDesk\ReportsTab;
use App\Filament\Pages\Settings\Sections\OrderDesk\TrackingTab;
use App\Filament\Pages\Settings\Sections\OrderDesk\ViewsTab;
use App\Models\Order;
use App\Services\Admin\TableViewPresets;
use App\Services\Dashboard\DashboardStats;
use App\Services\Orders\ShippingCarriers;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Users\AuditLogger;
use App\Settings\B2bSettings;
use App\Settings\OrderDeskSettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * Settings → «Заказы и отчёты» (NF-81). Every tab is a class of its own in Sections/OrderDesk. A tab stays hidden until
 * its feature exists (`isLive()`; stored values are kept: hidden fields are not saved), and while no tab is live the
 * page is neither in the menu nor open by its address.
 */
class ManageOrderDeskSettings extends SettingsPage
{
    use AdminOnlySettingsPage {
        canAccess as canAccessByRights;
    }

    /** The tabs in display order. */
    public const TABS = [ReportsTab::class, ManualOrderTab::class, PaymentTab::class, TrackingTab::class, ManagerTab::class, ViewsTab::class];

    protected static string $settings = OrderDeskSettings::class;

    protected static string $translationKey = 'order_desk';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 64;

    /** @var array{0: bool, 1: ReportSaleMode}|null the report settings before the save */
    private ?array $reportsBefore = null;

    public static function getNavigationLabel(): string
    {
        return __('order_desk.title');
    }

    public function getTitle(): string
    {
        return __('order_desk.title');
    }

    public static function hasLiveTab(): bool
    {
        foreach (self::TABS as $tab) {
            if ($tab::isLive()) {
                return true;
            }
        }

        return false;
    }

    public static function canAccess(): bool
    {
        return static::hasLiveTab() && static::canAccessByRights();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::hasLiveTab() && parent::shouldRegisterNavigation();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('order_desk')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * Marks the saved delivery services, so their code is read-only (TR-02).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        // RP-19: the form ticks the shown presets, the setting keeps the hidden ones.
        if (array_key_exists('saved_views_hidden_presets', $data)) {
            $data['saved_views_hidden_presets'] = $this->otherPresets((array) $data['saved_views_hidden_presets']);
        }

        if (array_key_exists('shipping_carriers', $data)) {
            $data['shipping_carriers'] = array_map(fn (array $carrier): array => [...$carrier, 'stored' => true], (array) $data['shipping_carriers']);
        }

        return $data;
    }

    /**
     * TR-02: a service written in orders stays in the list with its code (switch it off instead).
     *
     * @param  list<array{code: string, name: string, url_template: string|null, active: bool}>  $carriers
     */
    private function assertCarriersKept(array $carriers): void
    {
        $removed = array_diff(
            array_column(app(OrderDeskSettings::class)->shipping_carriers, 'code'),
            array_column($carriers, 'code'),
        );

        if ($removed === []) {
            return;
        }

        $used = Order::withTrashed()->whereIn('shipping_carrier', array_values($removed))->value('shipping_carrier');

        if ($used !== null) {
            $name = app(ShippingCarriers::class)->find((string) $used)['name'] ?? (string) $used;

            throw ValidationException::withMessages(['data.shipping_carriers' => __('order_desk.tracking.errors.carrier_in_use', ['name' => $name])]);
        }
    }

    /**
     * Converts the form values to the property types. Only the fields of visible tabs are in the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // CR-01: the debt of deferred payment is counted from the payment marks.
        if (array_key_exists('payments_enabled', $data) && ! $data['payments_enabled'] && app(B2bSettings::class)->credit_enabled) {
            throw ValidationException::withMessages(['data.payments_enabled' => __('b2b.errors.payments_locked')]);
        }

        // The select fields give strings, the settings properties are enums.
        foreach (['report_sale_mode' => ReportSaleMode::class, 'manual_order_status' => OrderStatus::class] as $key => $enum) {
            if (is_string($data[$key] ?? null)) {
                $data[$key] = $enum::from($data[$key]);
            }
        }

        if (array_key_exists('manual_consent_text', $data)) {
            $data['manual_consent_text'] = filled($data['manual_consent_text']) ? trim((string) $data['manual_consent_text']) : null;
        }

        if (array_key_exists('manual_order_sources', $data)) {
            $data['manual_order_sources'] = array_values(array_unique(array_filter(
                array_map(fn (mixed $source): string => trim((string) $source), (array) $data['manual_order_sources']),
                fn (string $source): bool => $source !== '',
            )));
        }

        if (array_key_exists('saved_views_hidden_presets', $data)) {
            $data['saved_views_hidden_presets'] = $this->otherPresets((array) $data['saved_views_hidden_presets']);
        }

        // The repeater keys its rows by UUID, the setting is a list.
        if (array_key_exists('shipping_carriers', $data)) {
            $data['shipping_carriers'] = array_values(array_map(fn (array $carrier): array => [
                'code' => trim((string) $carrier['code']),
                'name' => trim((string) $carrier['name']),
                'url_template' => filled($carrier['url_template'] ?? null) ? trim((string) $carrier['url_template']) : null,
                'active' => (bool) ($carrier['active'] ?? false),
            ], (array) $data['shipping_carriers']));
            $this->assertCarriersKept($data['shipping_carriers']);
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $codes
     * @return list<string> the preset codes not in the list
     */
    private function otherPresets(array $codes): array
    {
        return array_values(array_diff(array_keys(app(TableViewPresets::class)->settingOptions()), $codes));
    }

    protected function beforeSave(): void
    {
        $settings = app(OrderDeskSettings::class);
        $this->reportsBefore = [$settings->reports_enabled, $settings->report_sale_mode];
    }

    /**
     * NF-81: a change of this page goes to the journal, without the values.
     */
    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(AuditAction::OrderDeskSettingsChanged);

        // RP-08: switching the reports on or changing what counts as a sale recalculates everything.
        $settings = app(OrderDeskSettings::class);

        if ($this->reportsBefore !== null && $settings->reports_enabled
            && (! $this->reportsBefore[0] || $settings->report_sale_mode !== $this->reportsBefore[1])) {
            app(ReportDirtyDays::class)->rebuild();
        }

        app(DashboardStats::class)->forget();
    }
}
