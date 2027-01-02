<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\DiscountFloor;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Discounts\GeneralTab;
use App\Services\Users\AuditLogger;
use App\Settings\DiscountSettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Автоскидки» (NF-89). The tabs are classes in Sections/Discounts; hidden and closed while none is live.
 */
class ManageDiscountSettings extends SettingsPage
{
    use AdminOnlySettingsPage {
        canAccess as canAccessByRights;
    }

    /** The tabs in display order. */
    public const TABS = [GeneralTab::class];

    protected static string $settings = DiscountSettings::class;

    protected static string $translationKey = 'discounts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 66;

    public static function getNavigationLabel(): string
    {
        return __('discounts.settings.title');
    }

    public function getTitle(): string
    {
        return __('discounts.settings.title');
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
            Tabs::make('discounts')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (is_string($data['floor'] ?? null)) {
            $data['floor'] = DiscountFloor::from($data['floor']);
        }

        return $data;
    }

    /**
     * RB-12: a change of this page goes to the journal, without the values.
     */
    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(AuditAction::DiscountSettingsChanged);
    }
}
