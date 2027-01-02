<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Enums\CarrierCheckResult;
use App\Enums\CookieBannerMode;
use App\Enums\FeatureArea;
use App\Enums\PhoneVerificationDriver;
use App\Filament\Pages\Settings\ManageAgeGateSettings;
use App\Filament\Pages\Settings\ManageAppearanceSettings;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Pages\Settings\ManageContentSettings;
use App\Filament\Pages\Settings\ManageCustomerSettings;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageDiscountSettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Pages\Settings\ManageLegalSettings;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Pages\Settings\ManagePhoneVerificationSettings;
use App\Filament\Pages\Settings\ManagePricingSettings;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Filament\Pages\Settings\ManageSecuritySettings;
use App\Filament\Pages\Settings\ManageTelegramSettings;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Models\User;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Loyalty\ReferralFeatures;
use App\Services\Telegram\TelegramBotSetup;
use App\Services\Users\PermissionService;
use App\Settings\AgeGateSettings;
use App\Settings\AppearanceSettings;
use App\Settings\B2bSettings;
use App\Settings\CatalogSettings;
use App\Settings\ContentSettings;
use App\Settings\CustomerSettings;
use App\Settings\DeliverySettings;
use App\Settings\DiscountSettings;
use App\Settings\HelpSettings;
use App\Settings\IntegrationSettings;
use App\Settings\LegalSettings;
use App\Settings\LoyaltySettings;
use App\Settings\MarketingSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\PhoneVerificationSettings;
use App\Settings\PricingSettings;
use App\Settings\ReengagementSettings;
use App\Settings\ReviewSettings;
use App\Settings\SalesSettings;
use App\Settings\SecuritySettings;
use App\Settings\TelegramSettings;
use App\Settings\WarehouseSettings;
use Closure;

/**
 * The registry of the functions that a switch in the settings turns on (HN-05, D-431). A new `*_enabled` setting goes
 * either here or into {@see EXCEPTIONS}; a test enforces it (NF-187). Nothing here queries the database.
 */
final class FeatureCatalog
{
    /**
     * Switches that are not functions of their own, `Class::property` => the reason.
     *
     * @var array<string, string>
     */
    public const EXCEPTIONS = [
        CatalogSettings::class.'::bundle_feed_enabled' => 'Part of the bundles: whether they go into the product feed.',
        ContentSettings::class.'::blog_rss_enabled' => 'Part of the blog.',
        ContentSettings::class.'::collections_index_enabled' => 'Part of the collections: the page that lists them.',
        DeliverySettings::class.'::cdek_enabled' => 'One delivery service of the delivery services function.',
        DeliverySettings::class.'::pochta_enabled' => 'One delivery service of the delivery services function.',
        DeliverySettings::class.'::boxberry_enabled' => 'One delivery service of the delivery services function.',
        DeliverySettings::class.'::yandex_enabled' => 'One delivery service of the delivery services function.',
        DeliverySettings::class.'::fake_enabled' => 'The test service of local and test environments only.',
        DeliverySettings::class.'::pickup_map_enabled' => 'Part of the pickup points: the map behind the list.',
        ReengagementSettings::class.'::abandoned_cart_promo_enabled' => 'Part of the abandoned cart reminder.',
        ReengagementSettings::class.'::chain_welcome_enabled' => 'One chain of the chains function.',
        ReengagementSettings::class.'::chain_winback_enabled' => 'One chain of the chains function.',
        ReengagementSettings::class.'::chain_repeat_enabled' => 'One chain of the chains function.',
        ReviewSettings::class.'::guest_phone_enabled' => 'Part of the reviews: how a guest confirms the phone.',
        ReviewSettings::class.'::photos_enabled' => 'Part of the reviews.',
        ReviewSettings::class.'::json_ld_enabled' => 'Part of the reviews: the rating for search engines.',
        TelegramSettings::class.'::autologin_enabled' => 'Part of the Mini App: signing in without a password.',
        HelpSettings::class.'::hints_enabled' => 'A help aid of the admin panel, switched on the «Подсказки» page, not a function of the shop.',
        HelpSettings::class.'::checklist_enabled' => 'A help aid of the admin panel, switched on the «Подсказки» page, not a function of the shop.',
        HelpSettings::class.'::center_enabled' => 'A help aid of the admin panel, switched on the «Подсказки» page, not a function of the shop.',
    ];

    /** @var array<string, Feature>|null */
    private ?array $features = null;

    /** @return array<string, Feature> keyed by the feature key, in page order */
    public function all(): array
    {
        return $this->features ??= $this->build();
    }

    public function find(string $key): Feature
    {
        return $this->all()[$key];
    }

    /**
     * The functions whose settings the staff member may change.
     *
     * @return array<string, Feature>
     */
    public function visibleTo(User $user): array
    {
        $permissions = app(PermissionService::class);

        return array_filter($this->all(), fn (Feature $feature): bool => $permissions->allows($user, $feature->permission()));
    }

    /** @return array<string, Feature> */
    private function build(): array
    {
        $features = [];

        foreach ([...$this->sales(), ...$this->deliveryFeatures(), ...$this->catalog(), ...$this->warehouse(), ...$this->prices(), ...$this->marketing(), ...$this->content(), ...$this->integrations(), ...$this->telegram(), ...$this->security()] as $feature) {
            $features[$feature->key] = $feature;
        }

        return $features;
    }

    /** @return list<Feature> */
    private function sales(): array
    {
        $desk = ManageOrderDeskSettings::class;
        $b2b = ManageB2bSettings::class;

        return [
            new Feature('manual_order', OrderDeskSettings::class, 'manual_order_enabled', FeatureArea::Sales, $desk, [], 'order_desk.tabs.manual_order'),
            new Feature('payments', OrderDeskSettings::class, 'payments_enabled', FeatureArea::Sales, $desk, [], 'order_desk.tabs.payments'),
            new Feature('tracking_numbers', OrderDeskSettings::class, 'tracking_enabled', FeatureArea::Sales, $desk, [], 'order_desk.tabs.tracking'),
            new Feature('manager_field', OrderDeskSettings::class, 'manager_field_enabled', FeatureArea::Sales, $desk, [], 'order_desk.tabs.manager'),
            new Feature('saved_views', OrderDeskSettings::class, 'saved_views_enabled', FeatureArea::Sales, $desk, [], 'order_desk.tabs.views'),
            new Feature('reports', OrderDeskSettings::class, 'reports_enabled', FeatureArea::Sales, $desk, [], 'order_desk.tabs.reports'),
            new Feature('registration', CustomerSettings::class, 'registration_enabled', FeatureArea::Sales, ManageCustomerSettings::class),
            new Feature('companies', B2bSettings::class, 'companies_enabled', FeatureArea::Sales, $b2b, [], 'b2b.tabs.companies'),
            new Feature('credit', B2bSettings::class, 'credit_enabled', FeatureArea::Sales, $b2b, [
                $this->need('payments', fn (): bool => app(OrderDeskSettings::class)->payments_enabled),
            ], 'b2b.tabs.credit'),
            new Feature('quick_order', B2bSettings::class, 'quick_order_enabled', FeatureArea::Sales, $b2b, [], 'b2b.tabs.quick_order'),
            new Feature('phone_verification', PhoneVerificationSettings::class, 'enabled', FeatureArea::Sales, ManagePhoneVerificationSettings::class, [
                $this->need('sms_service', fn (): bool => $this->smsServiceReady()),
                $this->need('phone_scenario', null, false),
            ]),
            new Feature('age_gate', AgeGateSettings::class, 'enabled', FeatureArea::Sales, ManageAgeGateSettings::class),
            new Feature('cookie_banner', LegalSettings::class, 'cookie_banner_enabled', FeatureArea::Sales, ManageLegalSettings::class, [
                $this->need('cookie_text', fn (): bool => $this->cookieTextFilled()),
            ]),
            new Feature('cookie_journal', LegalSettings::class, 'cookie_journal_enabled', FeatureArea::Sales, ManageLegalSettings::class, [
                $this->need('cookie_banner', fn (): bool => app(LegalSettings::class)->cookie_banner_enabled && $this->cookieTextFilled()),
            ]),
        ];
    }

    /** @return list<Feature> */
    private function deliveryFeatures(): array
    {
        $page = ManageDeliverySettings::class;
        $carriers = $this->need('carriers', fn (): bool => app(DeliveryFeatures::class)->carriers());
        $trackingNumber = $this->need('tracking_number', fn (): bool => app(OrderDeskSettings::class)->tracking_enabled);

        return [
            new Feature('dimensions', DeliverySettings::class, 'dimensions_enabled', FeatureArea::Delivery, $page, [], 'delivery_settings.tabs.dimensions'),
            new Feature('zones', DeliverySettings::class, 'zones_enabled', FeatureArea::Delivery, $page, [
                $this->need('weight_for_zones', fn (): bool => app(DeliverySettings::class)->dimensions_enabled, false),
            ], 'delivery_settings.tabs.zones'),
            new Feature('carriers', DeliverySettings::class, 'carriers_enabled', FeatureArea::Delivery, $page, [
                $this->need('dimensions', fn (): bool => app(DeliverySettings::class)->dimensions_enabled),
                $this->need('carrier_driver', fn (): bool => app(CarrierManager::class)->hasDrivers()),
                $this->need('carrier_keys', null, false),
            ], 'delivery_settings.tabs.carriers'),
            new Feature('pickup', DeliverySettings::class, 'pickup_enabled', FeatureArea::Delivery, $page, [$carriers], 'delivery_settings.tabs.pickup'),
            new Feature('shipments', DeliverySettings::class, 'shipments_enabled', FeatureArea::Delivery, $page, [
                $carriers,
                $trackingNumber,
                $this->need('privacy_policy', fn (): bool => app(DeliverySettings::class)->policy_updated),
            ], 'delivery_settings.tabs.shipments'),
            new Feature('auto_tracking', DeliverySettings::class, 'tracking_enabled', FeatureArea::Delivery, $page, [$carriers, $trackingNumber], 'delivery_settings.tabs.shipments'),
            new Feature('address_hints', DeliverySettings::class, 'address_hints_enabled', FeatureArea::Delivery, $page, [
                $this->need('hints_key', fn (): bool => $this->hintsKeyChecked()),
                $this->need('privacy_policy', fn (): bool => app(DeliverySettings::class)->policy_updated),
            ], 'delivery_settings.tabs.hints'),
        ];
    }

    /** @return list<Feature> */
    private function catalog(): array
    {
        $page = ManageCatalogSettings::class;
        $general = 'shop.settings.catalog.tabs.general';
        $bundles = 'bundles.settings.tab';
        $tabbed = fn (string $key, string $property, string $tab, array $dependencies = []): Feature => new Feature($key, CatalogSettings::class, $property, FeatureArea::Catalog, $page, $dependencies, $tab);
        $bundlesOn = $this->need('bundles', fn (): bool => app(CatalogSettings::class)->bundles_enabled);

        return [
            $tabbed('wishlist', 'wishlist_enabled', $general),
            $tabbed('bought_together', 'bought_together_enabled', $general, [$this->need('manual_links', null, false)]),
            $tabbed('auto_similar', 'auto_similar_enabled', $general),
            $tabbed('recently_viewed', 'recently_viewed_enabled', $general),
            $tabbed('cart_related', 'cart_related_enabled', $general, [$this->need('manual_links', null, false)]),
            $tabbed('search_layout_fix', 'search_layout_fix_enabled', $general),
            $tabbed('stock_subscriptions', 'stock_subscriptions_enabled', $general, [
                $this->need('no_backorder', fn (): bool => ! app(SalesSettings::class)->allow_backorder),
                $this->need('stock_tracking', fn (): bool => app(SalesSettings::class)->stock_tracking),
            ]),
            $tabbed('bundles', 'bundles_enabled', $bundles),
            $tabbed('bundle_choice', 'bundle_choice_enabled', $bundles, [$bundlesOn]),
            $tabbed('together', 'together_enabled', $bundles, [
                $this->need('discounts', fn (): bool => app(DiscountSettings::class)->enabled),
                $this->need('together_rules', null, false),
            ]),
        ];
    }

    /** @return list<Feature> */
    private function warehouse(): array
    {
        $page = ManageWarehouseSettings::class;
        $feature = fn (string $key, string $property, string $tab): Feature => new Feature($key, WarehouseSettings::class, $property, FeatureArea::Warehouse, $page, [], 'warehouse.settings.tabs.'.$tab);

        return [
            $feature('stock_journal', 'journal_enabled', 'journal'),
            $feature('receiving', 'receiving_enabled', 'receiving'),
            $feature('stocktaking', 'stocktaking_enabled', 'stocktaking'),
            $feature('low_stock', 'low_stock_enabled', 'low_stock'),
            $feature('returns', 'returns_enabled', 'returns'),
        ];
    }

    /** @return list<Feature> */
    private function prices(): array
    {
        $loyalty = ManageLoyaltySettings::class;

        return [
            new Feature('auto_discounts', DiscountSettings::class, 'enabled', FeatureArea::Prices, ManageDiscountSettings::class, [
                $this->need('discount_rules', null, false),
            ], 'discounts.settings.tabs.general'),
            new Feature('tier_hint', PricingSettings::class, 'tier_hint_enabled', FeatureArea::Prices, ManagePricingSettings::class, [
                $this->need('tier_prices', null, false),
            ]),
            new Feature('contract_prices', B2bSettings::class, 'contract_prices_enabled', FeatureArea::Prices, ManageB2bSettings::class, [
                $this->need('price_lists', null, false),
            ], 'b2b.tabs.contract_prices'),
            new Feature('certificates', LoyaltySettings::class, 'certificates_enabled', FeatureArea::Prices, $loyalty, [], 'certificates.settings.tab'),
            new Feature('points', LoyaltySettings::class, 'points_enabled', FeatureArea::Prices, $loyalty, [], 'loyalty.settings.points_tab'),
            new Feature('referral', LoyaltySettings::class, 'referral_enabled', FeatureArea::Prices, $loyalty, [
                $this->need('points', fn (): bool => app(LoyaltySettings::class)->points_enabled),
                $this->need('phone_for_referral', fn (): bool => ! in_array('phone', app(ReferralFeatures::class)->missing(), true)),
            ], 'loyalty.settings.referral_tab'),
        ];
    }

    /** @return list<Feature> */
    private function marketing(): array
    {
        $reviews = ManageReviewSettings::class;
        $mailing = ManageReengagementSettings::class;
        $marketing = ManageMarketingSettings::class;
        $consent = $this->need('marketing_consent', fn (): bool => app(ReengagementSettings::class)->consent_enabled);
        $sending = fn (string $key, string $property, string $tab, array $dependencies = []): Feature => new Feature($key, ReengagementSettings::class, $property, FeatureArea::Marketing, $mailing, $dependencies, 'reengagement.settings.tabs.'.$tab);
        $promotion = fn (string $key, string $property, string $tab, array $dependencies = []): Feature => new Feature($key, MarketingSettings::class, $property, FeatureArea::Marketing, $marketing, $dependencies, $tab);

        return [
            new Feature('reviews', ReviewSettings::class, 'enabled', FeatureArea::Marketing, $reviews, [], 'reviews.settings.tabs.general'),
            new Feature('review_requests', ReviewSettings::class, 'requests_enabled', FeatureArea::Marketing, $reviews, [
                $this->need('reviews', fn (): bool => app(ReviewSettings::class)->enabled),
                $this->need('request_channel', fn (): bool => app(ReviewSettings::class)->request_mail || app(ReviewSettings::class)->request_telegram),
            ], 'reviews.settings.tabs.reminder'),
            $sending('consent', 'consent_enabled', 'consent'),
            $sending('segments', 'segments_enabled', 'segments'),
            $sending('abandoned_cart', 'abandoned_cart_enabled', 'abandoned_cart', [
                $consent,
                $this->need('cart_channel', fn (): bool => app(ReengagementSettings::class)->abandoned_cart_email || app(ReengagementSettings::class)->abandoned_cart_telegram),
            ]),
            $sending('chains', 'chains_enabled', 'chains', [
                $consent,
                $this->need('chain', fn (): bool => app(ReengagementSettings::class)->chain_welcome_enabled || app(ReengagementSettings::class)->chain_winback_enabled || app(ReengagementSettings::class)->chain_repeat_enabled),
            ]),
            $sending('mailings', 'mailings_enabled', 'mailings', [$consent]),
            $sending('mail_templates', 'mail_templates_enabled', 'templates'),
            $promotion('feed', 'feed_enabled', 'marketing.tabs.feed'),
            $promotion('indexnow', 'indexnow_enabled', 'marketing.tabs.indexnow'),
            $promotion('llms', 'llms_enabled', 'marketing.tabs.search'),
            $promotion('metrika', 'metrika_enabled', 'marketing.tabs.metrika', [
                $this->need('counter_id', fn (): bool => filled(app(MarketingSettings::class)->metrika_counter_id)),
                $this->need('production', null, false),
            ]),
            $promotion('source', 'source_enabled', 'marketing.tabs.source'),
        ];
    }

    /** @return list<Feature> */
    private function content(): array
    {
        return [
            new Feature('blog', ContentSettings::class, 'blog_enabled', FeatureArea::Content, ManageContentSettings::class, [
                $this->need('published_post', null, false),
            ], 'blocks.settings.tabs.blog'),
            new Feature('collections', ContentSettings::class, 'collections_enabled', FeatureArea::Content, ManageContentSettings::class, [
                $this->need('collection_menu', null, false),
            ], 'blocks.settings.tabs.collections'),
            new Feature('pwa', AppearanceSettings::class, 'pwa_enabled', FeatureArea::Content, ManageAppearanceSettings::class, [
                $this->need('pwa_icon', fn (): bool => filled(app(AppearanceSettings::class)->pwa_icon)),
            ]),
        ];
    }

    /** @return list<Feature> */
    private function integrations(): array
    {
        $page = ManageIntegrationSettings::class;
        $feature = fn (string $key, string $property, string $tab, array $dependencies = []): Feature => new Feature($key, IntegrationSettings::class, $property, FeatureArea::Integrations, $page, $dependencies, 'integrations.tabs.'.$tab);
        $exchange = $this->need('exchange', fn (): bool => app(IntegrationSettings::class)->exchange_enabled);

        return [
            $feature('webhooks', 'webhooks_enabled', 'webhooks', [$this->need('webhook_endpoint', null, false)]),
            $feature('api', 'api_enabled', 'api', [$this->need('api_token', null, false)]),
            $feature('exchange', 'exchange_enabled', 'exchange', [
                $this->need('contacts_policy', fn (): bool => app(IntegrationSettings::class)->integrations_policy_ack, false),
            ]),
            $feature('exchange_import', 'exchange_import_enabled', 'exchange', [$exchange]),
            $feature('exchange_orders', 'exchange_orders_enabled', 'exchange', [$exchange]),
            $feature('tags', 'tags_enabled', 'automation'),
            $feature('automation', 'automation_enabled', 'automation'),
        ];
    }

    /** @return list<Feature> */
    private function telegram(): array
    {
        $page = ManageTelegramSettings::class;
        $feature = fn (string $key, string $property, array $dependencies): Feature => new Feature($key, TelegramSettings::class, $property, FeatureArea::Telegram, $page, $dependencies);
        $connected = $this->need('bot_connected', fn (): bool => app(TelegramBotSetup::class)->isConnected());
        $token = $this->need('bot_token', fn (): bool => trim((string) app(TelegramSettings::class)->bot_token) !== '');

        return [
            $feature('work_chat', 'enabled', [
                $token,
                $this->need('work_chat', fn (): bool => filled(app(TelegramSettings::class)->work_chat_id)),
            ]),
            $feature('work_chat_buttons', 'work_chat_buttons_enabled', [$connected]),
            $feature('miniapp', 'miniapp_enabled', [$token]),
            $feature('customer_telegram', 'customer_notifications_enabled', [$connected]),
            $feature('staff_workplace', 'staff_workplace_enabled', [
                $this->need('miniapp', fn (): bool => app(TelegramSettings::class)->miniapp_enabled),
                $connected,
            ]),
        ];
    }

    /** @return list<Feature> */
    private function security(): array
    {
        $page = ManageSecuritySettings::class;
        $feature = fn (string $key, string $property, string $tab): Feature => new Feature($key, SecuritySettings::class, $property, FeatureArea::Security, $page, [], 'security.tabs.'.$tab);

        return [
            $feature('two_factor', 'two_factor_enabled', 'two_factor'),
            $feature('sign_in_journal', 'sign_in_journal_enabled', 'journal'),
            $feature('lockout', 'lockout_enabled', 'journal'),
        ];
    }

    /** @param  (Closure(): bool)|null  $check */
    private function need(string $key, ?Closure $check, bool $blocking = true): FeatureDependency
    {
        return new FeatureDependency($key, $check, $blocking);
    }

    private function hintsKeyChecked(): bool
    {
        $settings = app(DeliverySettings::class);

        return filled($settings->hints_key) && ($settings->hints_check['result'] ?? null) === CarrierCheckResult::Ok->value;
    }

    private function cookieTextFilled(): bool
    {
        $legal = app(LegalSettings::class);

        return trim($legal->cookie_mode === CookieBannerMode::Choice ? $legal->cookie_choice_text : $legal->cookie_banner_text) !== '';
    }

    /** The chosen service can send: allowed here and, for SMS Aero, with its login and key. */
    private function smsServiceReady(): bool
    {
        $settings = app(PhoneVerificationSettings::class);
        $driver = PhoneVerificationDriver::tryFrom($settings->driver);

        if ($driver === null || (app()->isProduction() && ! $driver->allowedInProduction())) {
            return false;
        }

        return $driver !== PhoneVerificationDriver::SmsAero || (trim((string) $settings->provider_login) !== '' && trim((string) $settings->provider_api_key) !== '');
    }
}
