<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Debts;
use App\Filament\Pages\Liabilities;
use App\Filament\Pages\MailTemplates;
use App\Filament\Pages\SalesReports;
use App\Filament\Pages\Settings\ManageAppearanceSettings;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Pages\Settings\ManageContentSettings;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageDiscountSettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Pages\Settings\ManageLegalSettings;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Filament\Pages\Settings\ManageSecuritySettings;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Filament\Pages\SystemStatus;
use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use App\Filament\Resources\Collections\CollectionResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\CookieConsents\CookieConsentResource;
use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\DeliveryZones\DeliveryZoneResource;
use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\Mailings\MailingResource;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\PickupPoints\PickupPointResource;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\PromoLinks\PromoLinkResource;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Resources\StaffSignIns\StaffSignInResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use App\Filament\Resources\Stocktakes\StocktakeResource;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Models\User;
use App\Settings\HelpSettings;

/**
 * The registry of the in-admin help (HN-10, D-434): key, menu group and the pages an article is about. Titles are in
 * lang/ru/help_center.php, texts in resources/help/ru/<key>.md. A test compares the files with the registry.
 * Visibility needs no new right (D-433): an article is shown to who may open at least one of its pages.
 */
final class HelpArticles
{
    /** @var array<string, HelpArticle>|null */
    private ?array $articles = null;

    /** @return array<string, HelpArticle> keyed by article key, in menu order */
    public function all(): array
    {
        return $this->articles ??= $this->build();
    }

    public function find(string $key): ?HelpArticle
    {
        return $this->all()[$key] ?? null;
    }

    /** Whether the help is switched on (HN-10, `help.center_enabled`). */
    public function enabled(): bool
    {
        return app(HelpSettings::class)->center_enabled;
    }

    /** Whether the signed in staff member may read the article. */
    public function canSee(HelpArticle $article): bool
    {
        if (! auth()->user() instanceof User) {
            return false;
        }

        if ($article->pages === []) {
            return true;
        }

        foreach ($article->pages as $page) {
            if ($page::canAccess()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, HelpArticle> */
    public function visible(): array
    {
        return array_filter($this->all(), fn (HelpArticle $article): bool => $this->canSee($article));
    }

    /**
     * The articles about a page the person may read, for «Подробнее в справке»: registered for the page class itself
     * or, for a page of a resource, for the resource.
     *
     * @param  class-string  $page
     * @return list<HelpArticle>
     */
    public function about(string $page): array
    {
        $classes = [$page];

        if (method_exists($page, 'getResource')) {
            $classes[] = $page::getResource();
        }

        return array_values(array_filter(
            $this->visible(),
            fn (HelpArticle $article): bool => array_intersect($article->pages, $classes) !== [],
        ));
    }

    /** @return array<string, HelpArticle> */
    private function build(): array
    {
        $articles = [
            new HelpArticle('orders-reports', 'shop.navigation.sales', [ManageOrderDeskSettings::class, SalesReports::class, OrderResource::class]),
            new HelpArticle('companies', 'shop.navigation.sales', [ManageB2bSettings::class, CompanyResource::class]),
            new HelpArticle('price-lists', 'shop.navigation.sales', [ManageB2bSettings::class, PriceListResource::class]),
            new HelpArticle('deferred-payment', 'shop.navigation.sales', [ManageB2bSettings::class, Debts::class]),
            new HelpArticle('quick-order', 'shop.navigation.sales', [ManageB2bSettings::class]),
            new HelpArticle('delivery', 'shop.navigation.sales', [ManageDeliverySettings::class, DeliveryZoneResource::class, PickupPointResource::class, ShipmentResource::class]),
            new HelpArticle('bundles', 'shop.navigation.catalog', [ManageCatalogSettings::class, ProductResource::class]),
            new HelpArticle('warehouse', 'shop.navigation.warehouse', [ManageWarehouseSettings::class, StockReceiptResource::class, StocktakeResource::class, StockMovementResource::class, OrderReturnResource::class]),
            new HelpArticle('discounts', 'promo_admin.navigation.group', [ManageDiscountSettings::class, DiscountRuleResource::class]),
            new HelpArticle('reviews', 'promo_admin.navigation.group', [ManageReviewSettings::class, ReviewResource::class]),
            new HelpArticle('promotion', 'promo_admin.navigation.group', [ManageMarketingSettings::class, PromoLinkResource::class]),
            new HelpArticle('mailings', 'promo_admin.navigation.group', [ManageReengagementSettings::class, MailingResource::class, CustomerSegmentResource::class, MailTemplates::class]),
            new HelpArticle('certificates', 'promo_admin.navigation.group', [ManageLoyaltySettings::class, GiftCertificateResource::class, ReferralResource::class, Liabilities::class]),
            new HelpArticle('blog', 'shop.navigation.content', [ManageContentSettings::class, BlogPostResource::class, BlogRubricResource::class, CollectionResource::class]),
            new HelpArticle('webhooks', 'integrations.navigation.group', [ManageIntegrationSettings::class, WebhookEndpointResource::class]),
            new HelpArticle('api', 'integrations.navigation.group', [ManageIntegrationSettings::class, ApiTokenResource::class]),
            new HelpArticle('exchange', 'integrations.navigation.group', [ManageIntegrationSettings::class, ExchangeSourceResource::class]),
            new HelpArticle('automation', 'integrations.navigation.group', [ManageIntegrationSettings::class, AutomationRuleResource::class, TagResource::class]),
            new HelpArticle('appearance', 'shop.navigation.settings', [ManageAppearanceSettings::class]),
            new HelpArticle('accessibility', 'shop.navigation.settings', [ManageAppearanceSettings::class]),
            new HelpArticle('security', 'shop.navigation.settings', [ManageSecuritySettings::class, StaffSignInResource::class]),
            new HelpArticle('cookie', 'shop.navigation.settings', [ManageLegalSettings::class, CookieConsentResource::class]),
            new HelpArticle('sign-in', 'shop.navigation.system'),
            new HelpArticle('cron', 'shop.navigation.system', [Dashboard::class, SystemStatus::class]),
            new HelpArticle('server', 'shop.navigation.system'),
            new HelpArticle('hints', 'shop.navigation.system'),
        ];

        return array_column(array_map(fn (HelpArticle $a): array => [$a->key, $a], $articles), 1, 0);
    }
}
