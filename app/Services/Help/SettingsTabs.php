<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Pages\Settings\ManageContentSettings;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageDiscountSettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Filament\Pages\Settings\ManageSecuritySettings;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use Filament\Pages\Page;
use Illuminate\Support\Str;

/**
 * The tabs of the settings pages (HN-11): short name => translation key of the tab label. The header search and the
 * `page:<slug>#<tab>` links of the help articles use it instead of building every form; a test compares it with the
 * forms, so a new tab cannot be forgotten (D-434). Each of these pages keeps the active tab in the address.
 */
final class SettingsTabs
{
    /** @var array<class-string<Page>, array<string, string>> */
    public const TABS = [
        ManageB2bSettings::class => [
            'contract_prices' => 'b2b.tabs.contract_prices',
            'companies' => 'b2b.tabs.companies',
            'credit' => 'b2b.tabs.credit',
            'quick_order' => 'b2b.tabs.quick_order',
        ],
        ManageCatalogSettings::class => [
            'general' => 'shop.settings.catalog.tabs.general',
            'bundles' => 'bundles.settings.tab',
        ],
        ManageContentSettings::class => [
            'blog' => 'blocks.settings.tabs.blog',
            'collections' => 'blocks.settings.tabs.collections',
            'blocks' => 'blocks.settings.tabs.blocks',
        ],
        ManageDeliverySettings::class => [
            'dimensions' => 'delivery_settings.tabs.dimensions',
            'zones' => 'delivery_settings.tabs.zones',
            'carriers' => 'delivery_settings.tabs.carriers',
            'pickup' => 'delivery_settings.tabs.pickup',
            'shipments' => 'delivery_settings.tabs.shipments',
            'hints' => 'delivery_settings.tabs.hints',
            'journal' => 'delivery_settings.tabs.journal',
        ],
        ManageDiscountSettings::class => [
            'general' => 'discounts.settings.tabs.general',
        ],
        ManageIntegrationSettings::class => [
            'webhooks' => 'integrations.tabs.webhooks',
            'api' => 'integrations.tabs.api',
            'exchange' => 'integrations.tabs.exchange',
            'automation' => 'integrations.tabs.automation',
            'privacy' => 'integrations.tabs.privacy',
        ],
        ManageLoyaltySettings::class => [
            'certificates' => 'certificates.settings.tab',
            'points' => 'loyalty.settings.points_tab',
            'referral' => 'loyalty.settings.referral_tab',
        ],
        ManageMarketingSettings::class => [
            'feed' => 'marketing.tabs.feed',
            'indexnow' => 'marketing.tabs.indexnow',
            'search' => 'marketing.tabs.search',
            'metrika' => 'marketing.tabs.metrika',
            'source' => 'marketing.tabs.source',
        ],
        ManageOrderDeskSettings::class => [
            'reports' => 'order_desk.tabs.reports',
            'manual_order' => 'order_desk.tabs.manual_order',
            'payments' => 'order_desk.tabs.payments',
            'tracking' => 'order_desk.tabs.tracking',
            'manager' => 'order_desk.tabs.manager',
            'views' => 'order_desk.tabs.views',
        ],
        ManageReengagementSettings::class => [
            'consent' => 'reengagement.settings.tabs.consent',
            'sending' => 'reengagement.settings.tabs.sending',
            'segments' => 'reengagement.settings.tabs.segments',
            'abandoned_cart' => 'reengagement.settings.tabs.abandoned_cart',
            'chains' => 'reengagement.settings.tabs.chains',
            'mailings' => 'reengagement.settings.tabs.mailings',
            'templates' => 'reengagement.settings.tabs.templates',
        ],
        ManageReviewSettings::class => [
            'general' => 'reviews.settings.tabs.general',
            'publishing' => 'reviews.settings.tabs.publishing',
            'photos' => 'reviews.settings.tabs.photos',
            'notifications' => 'reviews.settings.tabs.notifications',
            'reminder' => 'reviews.settings.tabs.reminder',
            'data' => 'reviews.settings.tabs.data',
        ],
        ManageSecuritySettings::class => [
            'two_factor' => 'security.tabs.two_factor',
            'journal' => 'security.tabs.journal',
        ],
        ManageWarehouseSettings::class => [
            'journal' => 'warehouse.settings.tabs.journal',
            'receiving' => 'warehouse.settings.tabs.receiving',
            'stocktaking' => 'warehouse.settings.tabs.stocktaking',
            'low_stock' => 'warehouse.settings.tabs.low_stock',
            'returns' => 'warehouse.settings.tabs.returns',
        ],
    ];

    /**
     * The value of `?tab=` that opens the tab with this label: the key Filament gives a tab of a form with the `data`
     * state path (see Filament's Tabs\Tab::setUp()).
     */
    public static function queryValue(string $labelKey): string
    {
        return Str::slug(Str::transliterate((string) __($labelKey), strict: true)).'::data::tab';
    }

    /**
     * @param  class-string<Page>  $page
     */
    public static function url(string $page, ?string $labelKey = null): string
    {
        return $page::getUrl($labelKey === null ? [] : ['tab' => self::queryValue($labelKey)]);
    }
}
