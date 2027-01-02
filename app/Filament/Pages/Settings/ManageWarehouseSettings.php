<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\ReceivingCostMode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Warehouse\JournalTab;
use App\Filament\Pages\Settings\Sections\Warehouse\LowStockTab;
use App\Filament\Pages\Settings\Sections\Warehouse\ReceivingTab;
use App\Filament\Pages\Settings\Sections\Warehouse\ReturnsTab;
use App\Filament\Pages\Settings\Sections\Warehouse\StocktakingTab;
use App\Services\Catalog\CatalogVersion;
use App\Services\Home\HomePageRenderer;
use App\Services\Users\AuditLogger;
use App\Settings\WarehouseSettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Склад и возвраты» (NF-106, D-285). Every tab is a class of its own in Sections/Warehouse; a tab stays
 * hidden until its feature exists (`isLive()`; hidden fields are not saved), and while no tab is live the page is neither
 * in the menu nor open by its address.
 */
class ManageWarehouseSettings extends SettingsPage
{
    use AdminOnlySettingsPage {
        canAccess as canAccessByRights;
    }

    /** The tabs in display order. */
    public const TABS = [JournalTab::class, ReceivingTab::class, StocktakingTab::class, LowStockTab::class, ReturnsTab::class];

    protected static string $settings = WarehouseSettings::class;

    protected static string $translationKey = 'warehouse';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 67;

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

    public static function getNavigationLabel(): string
    {
        return __('warehouse.settings.title');
    }

    public function getTitle(): string
    {
        return __('warehouse.settings.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('warehouse')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * Converts the form values to the property types. Only the fields of visible tabs are in the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('journal_retention_months', $data)) {
            $data['journal_retention_months'] = (int) $data['journal_retention_months'];
        }

        if (array_key_exists('adjustment_reasons', $data)) {
            $data['adjustment_reasons'] = array_values(array_filter(array_map(
                fn (mixed $reason): string => trim((string) $reason),
                (array) $data['adjustment_reasons'],
            ), fn (string $reason): bool => $reason !== ''));
        }

        if (array_key_exists('receiving_cost_mode', $data) && is_string($data['receiving_cost_mode'])) {
            $data['receiving_cost_mode'] = ReceivingCostMode::from($data['receiving_cost_mode']);
        }

        if (array_key_exists('low_stock_hour', $data)) {
            $data['low_stock_hour'] = (int) $data['low_stock_hour'];
        }

        if (array_key_exists('low_stock_weekdays', $data)) {
            $days = array_map('intval', (array) $data['low_stock_weekdays']);
            sort($days);
            $data['low_stock_weekdays'] = $days;
        }

        if (array_key_exists('low_stock_recipients', $data)) {
            $data['low_stock_recipients'] = array_values(array_unique(array_filter(array_map(
                fn (mixed $email): string => trim((string) $email),
                (array) $data['low_stock_recipients'],
            ), fn (string $email): bool => $email !== '')));
        }

        foreach (['stocktaking_enabled', 'stocktaking_include_open_orders'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = (bool) $data[$flag];
            }
        }

        if (array_key_exists('returns_warn_days', $data)) {
            $data['returns_warn_days'] = (int) $data['returns_warn_days'];
        }

        foreach (['returns_money_text', 'returns_statement_intro', 'returns_statement_footer'] as $text) {
            if (array_key_exists($text, $data)) {
                $data[$text] = trim((string) $data[$text]);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (($data['receiving_cost_mode'] ?? null) instanceof ReceivingCostMode) {
            $data['receiving_cost_mode'] = $data['receiving_cost_mode']->value;
        }

        return $data;
    }

    /**
     * RB-12: a change of this page goes to the journal, without the values.
     */
    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(AuditAction::WarehouseSettingsChanged);
        // LS-04: the storefront label may follow the unit thresholds now.
        CatalogVersion::bump();
        HomePageRenderer::forget();
    }
}
