<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Content\BlocksTab;
use App\Filament\Pages\Settings\Sections\Content\BlogTab;
use App\Filament\Pages\Settings\Sections\Content\CollectionsTab;
use App\Services\Catalog\CatalogVersion;
use App\Services\Users\AuditLogger;
use App\Settings\ContentSettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Блог и подборки» (NF-97, D-260). Every tab is a class of its own in Sections/Content. A tab stays hidden
 * until its feature exists (`isLive()`; stored values are kept: hidden fields are not saved), and while no tab is live
 * the page is neither in the menu nor open by its address.
 */
class ManageContentSettings extends SettingsPage
{
    use AdminOnlySettingsPage {
        canAccess as canAccessByRights;
    }

    /** The tabs in display order. */
    public const TABS = [BlogTab::class, CollectionsTab::class, BlocksTab::class];

    protected static string $settings = ContentSettings::class;

    protected static string $translationKey = 'content';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?int $navigationSort = 66;

    public static function getNavigationLabel(): string
    {
        return __('blocks.settings.title');
    }

    public function getTitle(): string
    {
        return __('blocks.settings.title');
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
            Tabs::make('content')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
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
        foreach (['blog_per_page', 'blog_related_count', 'blog_rss_count', 'collections_index_min_products'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }

        foreach (['blog_intro', 'blog_default_author', 'blog_meta_title', 'blog_meta_description', 'collections_meta_title', 'collections_meta_description'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = trim((string) $data[$key]) === '' ? null : trim((string) $data[$key]);
            }
        }

        return $data;
    }

    /**
     * RB-12: a change of this page goes to the journal, without the values. BL-12: the blog settings are part of the
     * cached fragments.
     */
    protected function afterSave(): void
    {
        // Menus, blocks and the storefront depend on these switches.
        CatalogVersion::bump();
        app(AuditLogger::class)->record(AuditAction::ContentSettingsChanged);
    }
}
