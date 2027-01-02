<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\CarrierCheckResult;
use App\Enums\CarrierCode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Delivery\CarriersTab;
use App\Filament\Pages\Settings\Sections\Delivery\DimensionsTab;
use App\Filament\Pages\Settings\Sections\Delivery\HintsTab;
use App\Filament\Pages\Settings\Sections\Delivery\JournalTab;
use App\Filament\Pages\Settings\Sections\Delivery\PickupTab;
use App\Filament\Pages\Settings\Sections\Delivery\PolicySection;
use App\Filament\Pages\Settings\Sections\Delivery\ShipmentsTab;
use App\Filament\Pages\Settings\Sections\Delivery\ZonesTab;
use App\Jobs\SyncPickupPoints;
use App\Models\User;
use App\Services\Delivery\CarrierConnection;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DimensionSummary;
use App\Services\Delivery\Hints\AddressHints;
use App\Services\Delivery\PickupSync;
use App\Services\Users\AuditLogger;
use App\Settings\DeliverySettings;
use BackedEnum;
use Filament\Notifications\Notification;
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

    private const INTEGERS = ['default_weight_g', 'default_length_mm', 'default_width_mm', 'default_height_mm', 'package_weight_g', 'quote_cache_hours', 'handling_days', 'track_batch', 'track_interval_hours', 'track_max_days', 'auto_complete_delay_hours', 'hints_daily_limit'];

    private const FLAGS = [
        'dimensions_enabled', 'zones_enabled', 'carriers_enabled', 'pickup_enabled', 'pickup_map_enabled', 'policy_updated',
        'shipments_enabled', 'tracking_enabled', 'track_manual', 'auto_shipped', 'auto_completed', 'auto_complete_paid_only',
        'notify_shipment_arrived', 'notify_shipment_courier', 'notify_shipment_problem', 'address_hints_enabled',
        'hints_in_checkout', 'hints_in_account', 'hints_in_admin',
    ];

    private const CONFIG_INTEGERS = ['max_weight_g', 'max_side_mm', 'requests_per_minute'];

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
            PolicySection::make(),
            Tabs::make('delivery')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * Keys and check results never reach the page (NF-131).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['pickup_map_key'], $data['hints_key'], $data['hints_check'], $data['policy_services'], $data['auto_shipped_since'], $data['auto_completed_since']);

        foreach (CarrierCode::cases() as $code) {
            unset($data[$code->setting('secrets')], $data[$code->setting('check')]);
        }

        return $data;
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
        $secrets = $this->storeKeys($data);
        $data = $this->withParents($data);
        $data = $this->withMoments($data);
        $this->changedFields = [...$secrets, ...array_values(array_filter(array_keys($data), fn (string $field): bool => $settings->{$field} !== $data[$field]))];

        return $data;
    }

    /** «Проверить ключ» of the address hints (AH-01). */
    public function checkHints(): void
    {
        $user = auth()->user();

        if (! $this->canEdit() || ! $user instanceof User) {
            return;
        }

        // A typed key is stored first: the check is of what the form holds.
        $data = [];
        $changed = $this->storeHintsKey();
        $result = app(AddressHints::class)->check((int) $user->getKey());

        if ($changed) {
            app(AuditLogger::class)->record(AuditAction::DeliverySettingsChanged, data: ['fields' => ['hints_key']]);
        }

        Notification::make()
            ->{$result === CarrierCheckResult::Ok ? 'success' : 'warning'}()
            ->title($result?->label() ?? __('delivery_settings.hints_refused'))
            ->send();
    }

    private function storeHintsKey(): bool
    {
        $key = trim((string) ($this->data['hints_key_input'] ?? ''));
        $this->data['hints_key_input'] = null;

        if ($key === '') {
            return false;
        }

        $settings = app(DeliverySettings::class);
        $settings->hints_key = $key;
        // Another key has not been checked yet.
        $settings->hints_check = null;
        $settings->save();

        return true;
    }

    /** «Проверить подключение» (DL-05). */
    public function checkCarrier(CarrierCode $code): void
    {
        $user = auth()->user();

        if (! $this->canEdit() || ! $user instanceof User || ! app(CarrierManager::class)->implemented($code)) {
            return;
        }

        $result = app(CarrierConnection::class)->check($code, (int) $user->getKey());

        Notification::make()
            ->{$result === CarrierCheckResult::Ok ? 'success' : 'warning'}()
            ->title($result?->label() ?? __('delivery_settings.check_refused'))
            ->send();
    }

    /** «Удалить ключи» (DL-04). */
    public function deleteCarrierKeys(CarrierCode $code): void
    {
        if (! $this->canEdit() || ! app(CarrierManager::class)->implemented($code)) {
            return;
        }

        app(CarrierConnection::class)->deleteKeys($code);
        $this->data[$code->setting('enabled')] = false;
        app(AuditLogger::class)->record(AuditAction::DeliverySettingsChanged, data: ['fields' => [$code->setting('secrets')]]);
    }

    /** «Обновить сейчас» (PP-04): once in 10 minutes per service. */
    public function syncPoints(CarrierCode $code): void
    {
        $sync = app(PickupSync::class);

        if (! $this->canEdit() || ! app(CarrierManager::class)->implemented($code) || ! $sync->loads($code)) {
            return;
        }

        if (! Cache::add('delivery:sync-now:'.$code->value, 1, 600)) {
            Notification::make()->warning()->title(__('delivery_settings.sync.too_often'))->send();

            return;
        }

        SyncPickupPoints::dispatch($sync->start($code)->id);
        Notification::make()->success()->title(__('delivery_settings.sync.queued'))->send();
    }

    /**
     * Writes the typed keys, the map key and the other settings of the services before the switches are judged.
     *
     * @param  array<string, mixed>  $data  modified: the settings of a service are merged over the stored ones
     * @return list<string> the names of the changed keys, never their values
     */
    private function storeKeys(array &$data): array
    {
        $settings = app(DeliverySettings::class);
        $carriers = app(CarrierManager::class);
        $changed = [];

        foreach ($carriers->listed() as $code) {
            $name = $code->setting('config');

            if (! $carriers->implemented($code)) {
                continue;
            }

            if (is_array($data[$name] ?? null)) {
                $config = array_merge($settings->{$name}, $data[$name]);

                foreach (self::CONFIG_INTEGERS as $field) {
                    $config[$field] = filled($config[$field] ?? null) ? (int) $config[$field] : null;
                }

                $config = array_filter($config, fn (mixed $value): bool => $value !== null && $value !== '');

                if ($config != $settings->{$name}) {
                    $changed[] = $name;
                    $settings->{$name} = $config;
                    $settings->save();
                }

                unset($data[$name]);
            }

            $typed = [];

            foreach ($carriers->driver($code)->credentialFields() as $field) {
                $typed[$field->name] = $this->data['secret_'.$code->value.'_'.$field->name] ?? null;
                $this->data['secret_'.$code->value.'_'.$field->name] = null;
            }

            if (app(CarrierConnection::class)->storeKeys($code, $typed)) {
                $changed[] = $code->setting('secrets');
            }
        }

        if ($this->storeHintsKey()) {
            $changed[] = 'hints_key';
        }

        $key = trim((string) ($this->data['map_key_input'] ?? ''));
        $this->data['map_key_input'] = null;

        if ($key !== '') {
            $settings->pickup_map_key = $key;
            $settings->save();
            $changed[] = 'pickup_map_key';
        }

        return $changed;
    }

    /**
     * A switch whose parent is off, or a service without keys and a successful check, is not switched on (DL-01, NF-126).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withParents(array $data): array
    {
        $settings = app(DeliverySettings::class);
        $carriers = app(CarrierManager::class);
        $value = fn (string $name): mixed => array_key_exists($name, $data) ? $data[$name] : $settings->{$name};

        // With no service to connect, a stored «on» is switched off too: it must not start by itself later.
        if (! $carriers->hasDrivers()) {
            $data['carriers_enabled'] = false;
            $this->data['carriers_enabled'] = false;
        }

        // NF-132: nothing that hands data on is switched on before the policy says so.
        foreach (['pickup_map_enabled', 'shipments_enabled'] as $switch) {
            if (($data[$switch] ?? false) && ! $value('policy_updated')) {
                $data[$switch] = false;
                $this->data[$switch] = false;
            }
        }

        if (($data['address_hints_enabled'] ?? false) && (! $value('policy_updated') || ($settings->hints_check['result'] ?? null) !== CarrierCheckResult::Ok->value)) {
            $data['address_hints_enabled'] = false;
            $this->data['address_hints_enabled'] = false;
        }

        // A disabled toggle is not submitted: the stored value stays and does not act while the parent is off.
        foreach ($carriers->listed() as $code) {
            $switch = $code->setting('enabled');

            if (! ($data[$switch] ?? false) || $settings->{$switch}) {
                continue;
            }

            $allowed = $value('carriers_enabled')
                && $carriers->implemented($code) && $carriers->complete($code) && $carriers->checked($code) === CarrierCheckResult::Ok
                && (! $carriers->driver($code)->status()->needsAcceptance() || $value($code->setting('unverified_accepted')));

            if (! $allowed) {
                $data[$switch] = false;
                $this->data[$switch] = false;
                Notification::make()->warning()->title(__('delivery_settings.cannot_enable', ['carrier' => $code->label()]))->send();
            }
        }

        return $data;
    }

    /**
     * TK-07: when an automatic status change was switched on; NF-132: which services the policy was supplemented for.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withMoments(array $data): array
    {
        $settings = app(DeliverySettings::class);

        foreach (['auto_shipped', 'auto_completed'] as $switch) {
            if (($data[$switch] ?? false) && (! $settings->{$switch} || $settings->{$switch.'_since'} === null)) {
                $data[$switch.'_since'] = now()->toIso8601String();
            }
        }

        if (($data['policy_updated'] ?? false) && ! $settings->policy_updated) {
            $data['policy_services'] = array_map(fn (CarrierCode $code): string => $code->value, app(CarrierManager::class)->enabledCodes());
        }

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
