<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Delivery\CarriersTab;
use App\Filament\Pages\Settings\Sections\Delivery\DimensionsTab;
use App\Filament\Pages\Settings\Sections\Delivery\HintsTab;
use App\Filament\Pages\Settings\Sections\Delivery\JournalTab;
use App\Filament\Pages\Settings\Sections\Delivery\PickupTab;
use App\Filament\Pages\Settings\Sections\Delivery\ShipmentsTab;
use App\Filament\Pages\Settings\Sections\Delivery\ZonesTab;
use App\Services\Delivery\DimensionSummary;
use App\Services\Users\AuditLogger;
use App\Settings\DeliverySettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;

/**
 * Settings → «Доставка» (NF-126). Every tab is a class of its own in Sections/Delivery; a tab stays hidden until its
 * part of the stage exists (`isLive()`; hidden fields are not saved).
 */
class ManageDeliverySettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    /** The tabs in display order. */
    public const TABS = [DimensionsTab::class, ZonesTab::class, CarriersTab::class, PickupTab::class, ShipmentsTab::class, HintsTab::class, JournalTab::class];

    private const INTEGERS = ['default_weight_g', 'default_length_mm', 'default_width_mm', 'default_height_mm', 'package_weight_g'];

    private const FLAGS = ['dimensions_enabled', 'zones_enabled'];

    protected static string $settings = DeliverySettings::class;

    protected static string $translationKey = 'delivery';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 69;

    /** @var list<string> names of the fields the last save changed (RB-12) */
    private array $changedFields = [];

    public static function getNavigationLabel(): string
    {
        return __('delivery_settings.title');
    }

    public function getTitle(): string
    {
        return __('delivery_settings.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('delivery')->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        foreach (self::INTEGERS as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = (int) $data[$field];
            }
        }

        foreach (self::FLAGS as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = (bool) $data[$field];
            }
        }

        if (array_key_exists('no_delivery_text', $data)) {
            $data['no_delivery_text'] = filled($data['no_delivery_text']) ? trim((string) $data['no_delivery_text']) : null;
        }

        $settings = app(DeliverySettings::class);
        $this->changedFields = array_values(array_filter(array_keys($data), fn (string $field): bool => $settings->{$field} !== $data[$field]));

        return $data;
    }

    protected function afterSave(): void
    {
        Cache::forget(DimensionSummary::CACHE_KEY);

        if ($this->changedFields !== []) {
            app(AuditLogger::class)->record(AuditAction::DeliverySettingsChanged, data: ['fields' => $this->changedFields]);
        }
    }
}
