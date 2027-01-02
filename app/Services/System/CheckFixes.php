<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\CheckGroup;
use App\Enums\CheckStatus;
use App\Filament\Pages\HelpCenter;
use App\Filament\Pages\Settings\FeatureOverview;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageContentSettings;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageDiscountSettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Pages\Settings\ManageLegalSettings;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Pages\Settings\ManageNotificationSettings;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Pages\Settings\ManagePhoneVerificationSettings;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Filament\Pages\Settings\ManageSecuritySettings;
use App\Filament\Pages\Settings\ManageTelegramSettings;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Filament\Resources\Attributes\AttributeResource;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\Pages\PageResource;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\Stocktakes\StocktakeResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Models\User;
use App\Services\Help\HelpArticles;
use App\Services\Telegram\TelegramDoctor;
use App\Services\Users\PermissionService;
use Filament\Pages\Page;
use Filament\Resources\Resource;

/**
 * Which group every row of the «Состояние» page belongs to and where it is fixed (HN-13). A new check needs a line in
 * {@see GROUPS} and either a fix in {@see targets()} or an entry in {@see HOSTING}; a test enforces it (NF-190).
 * The keys of the per-extension rows and of the Telegram rows are folded into `extension` and `telegram`.
 */
final class CheckFixes
{
    /**
     * Rows that cannot be fixed in the admin panel, with the reason: the hosting control panel, `.env`, the command line
     * or the server itself. They link to the help article `server` («Хостинг и сервер»), see {@see link()}.
     *
     * @var array<string, string>
     */
    public const HOSTING = [
        'php_version' => 'The PHP version is chosen in the hosting panel.',
        'extension' => 'PHP extensions are switched on in the hosting panel.',
        'gd_webp' => 'A build option of the GD extension of the hosting.',
        'pcntl' => 'An extension of the command line PHP that cron runs, set in the hosting panel.',
        'storage_writable' => 'Folder permissions on the server.',
        'cache_writable' => 'Folder permissions on the server.',
        'storage_link' => 'A symbolic link on the server (`php artisan storage:link`).',
        'feed_dir' => 'Folder permissions on the server.',
        'feed_parts_dir' => 'Folder permissions on the server.',
        'exchange_in_dir' => 'Folder permissions on the server.',
        'exchange_out_dir' => 'Folder permissions on the server.',
        'app_key' => 'The `.env` file and the command line.',
        'app_debug' => 'The `.env` file.',
        'app_url' => 'The `.env` file.',
        'app_env' => 'The `.env` file.',
        'trusted_hosts' => 'The `.env` file.',
        'client_ip' => 'The proxy settings of the hosting.',
        'session_secure' => 'The `.env` file.',
        'cache_store' => 'The `.env` file.',
        'queue_connection' => 'The `.env` file.',
        'log_level' => 'The `.env` file.',
        'mail_mailer' => 'Server mail: the `.env` file.',
        'mail_from' => 'Server mail: the `.env` file.',
        'mail_host' => 'Server mail: the `.env` file.',
        'marketing_mailbox' => 'Server mail: the `.env` file.',
        'database' => 'The database server is managed in the hosting panel.',
        'queue_pending' => 'The queue table: migrations from the command line.',
        'queue_failed' => 'Failed jobs are read in the log and repeated from the command line.',
        'upload_max_filesize' => 'PHP settings of the hosting.',
        'post_max_size' => 'PHP settings of the hosting.',
        'memory_limit' => 'PHP settings of the hosting.',
        'max_execution_time' => 'PHP settings of the hosting.',
        'exception_ignore_args' => 'PHP settings of the hosting.',
        'review_uploads' => 'PHP settings of the hosting (the upload limits).',
        'photos_size' => 'Disk space and folder permissions of the hosting.',
        'dompdf' => 'PHP extensions and folder permissions on the server.',
        'server_time' => 'The clock of the server.',
        'variant_aggregates' => 'Repaired from the command line (`php artisan shop:variants-rollup`).',
    ];

    /** Rows fixed by cron: they open the cron instructions (AD-11). */
    private const CRON = ['scheduler', 'content_run'];

    /** @var array<string, CheckGroup> */
    private const GROUPS = [
        'php_version' => CheckGroup::Server, 'extension' => CheckGroup::Server, 'gd_webp' => CheckGroup::Server,
        'pcntl' => CheckGroup::Server, 'storage_writable' => CheckGroup::Server, 'cache_writable' => CheckGroup::Server,
        'storage_link' => CheckGroup::Server, 'feed_dir' => CheckGroup::Server, 'feed_parts_dir' => CheckGroup::Server,
        'exchange_in_dir' => CheckGroup::Server, 'exchange_out_dir' => CheckGroup::Server, 'app_key' => CheckGroup::Server,
        'app_debug' => CheckGroup::Server, 'app_url' => CheckGroup::Server, 'app_env' => CheckGroup::Server,
        'trusted_hosts' => CheckGroup::Server, 'client_ip' => CheckGroup::Server, 'session_secure' => CheckGroup::Server,
        'cache_store' => CheckGroup::Server, 'queue_connection' => CheckGroup::Server, 'log_level' => CheckGroup::Server,
        'mail_mailer' => CheckGroup::Server, 'mail_from' => CheckGroup::Server, 'mail_host' => CheckGroup::Server,
        'marketing_mailbox' => CheckGroup::Server, 'database' => CheckGroup::Server, 'queue_pending' => CheckGroup::Server,
        'queue_failed' => CheckGroup::Server, 'scheduler' => CheckGroup::Server, 'upload_max_filesize' => CheckGroup::Server,
        'post_max_size' => CheckGroup::Server, 'memory_limit' => CheckGroup::Server, 'max_execution_time' => CheckGroup::Server,
        'exception_ignore_args' => CheckGroup::Server, 'photos_size' => CheckGroup::Server, 'dompdf' => CheckGroup::Server,
        'server_time' => CheckGroup::Server,

        'order_notifications' => CheckGroup::Shop, 'legal_pages' => CheckGroup::Shop, 'staff_roles' => CheckGroup::Shop,
        'attribute_migration' => CheckGroup::Shop, 'variant_skus' => CheckGroup::Shop, 'variant_aggregates' => CheckGroup::Shop,

        'feed_build' => CheckGroup::Features, 'indexnow_queue' => CheckGroup::Features, 'order_desk' => CheckGroup::Features,
        'delivery_connections' => CheckGroup::Features, 'report_days' => CheckGroup::Features,
        'report_timezone' => CheckGroup::Features, 'reviews' => CheckGroup::Features,
        'review_requests' => CheckGroup::Features, 'review_uploads' => CheckGroup::Features,
        'discounts' => CheckGroup::Features, 'blog' => CheckGroup::Features, 'collections' => CheckGroup::Features,
        'content_run' => CheckGroup::Features, 'bundles' => CheckGroup::Features, 'warehouse' => CheckGroup::Features,
        'stock_journal' => CheckGroup::Features, 'stock_journal_match' => CheckGroup::Features,
        'stocktake_open' => CheckGroup::Features, 'low_stock_digest' => CheckGroup::Features,
        'exchange_sources' => CheckGroup::Features, 'price_lists' => CheckGroup::Features,
        'api_tokens' => CheckGroup::Features, 'companies' => CheckGroup::Features,
        'credit_payments' => CheckGroup::Features, 'automation_rules' => CheckGroup::Features,
        'certificates' => CheckGroup::Features, 'loyalty' => CheckGroup::Features, 'referral' => CheckGroup::Features,
        'webhooks' => CheckGroup::Features, 'two_factor' => CheckGroup::Features,
        'cookie_choice' => CheckGroup::Features, 'telegram' => CheckGroup::Features,
        'phone_verification' => CheckGroup::Features,
    ];

    /** The key a row is listed under: extension rows and Telegram rows share one entry. */
    public static function family(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'ext_') => 'extension',
            in_array($key, TelegramDoctor::KEYS, true) => 'telegram',
            default => $key,
        };
    }

    /** Null for a check that was not assigned. */
    public static function group(string $key): ?CheckGroup
    {
        return self::GROUPS[self::family($key)] ?? null;
    }

    /**
     * The place where a row that is not «OK» is fixed; null for an «OK» row. A row of {@see HOSTING} links to the help
     * article `server`, shown only while the help is on (HN-10) and the article is visible.
     */
    public static function link(CheckResult $result): ?FixLink
    {
        if ($result->status === CheckStatus::Ok) {
            return null;
        }

        $family = self::family($result->key);

        // The feed that was never built waits for cron, a failed build is looked at on the settings page.
        if (in_array($family, self::CRON, true)
            || ($family === 'feed_build' && $result->value === __('system.values.never'))) {
            return self::cron();
        }

        if (array_key_exists($family, self::HOSTING)) {
            return self::serverArticle();
        }

        $targets = self::targets()[$family] ?? [];

        if ($targets === []) {
            return null;
        }

        return new FixLink(
            fn (): string => self::firstAccessible($targets)::getUrl(),
            fn (): string => $family === 'order_notifications'
                ? __('help.doctor.open')
                : __('system.fix.open', ['place' => self::place(self::firstAccessible($targets))]),
            fn (): bool => self::firstAccessible($targets) !== null,
        );
    }

    /**
     * For every row fixed in the admin panel the pages that fix it, the first one the staff member may open is linked.
     *
     * @return array<string, list<class-string<Page>|class-string<resource>>>
     */
    public static function targets(): array
    {
        return [
            'order_notifications' => [ManageNotificationSettings::class],
            'legal_pages' => [PageResource::class],
            'staff_roles' => [UserResource::class],
            'attribute_migration' => [AttributeResource::class],
            'variant_skus' => [ProductResource::class],
            'feed_build' => [ManageMarketingSettings::class],
            'indexnow_queue' => [ManageMarketingSettings::class],
            'order_desk' => [ManageOrderDeskSettings::class, FeatureOverview::class],
            'delivery_connections' => [ManageDeliverySettings::class],
            'report_days' => [ManageOrderDeskSettings::class, FeatureOverview::class],
            'report_timezone' => [ManageOrderDeskSettings::class, FeatureOverview::class],
            'reviews' => [ManageReviewSettings::class, FeatureOverview::class],
            'review_requests' => [ManageReviewSettings::class, FeatureOverview::class],
            'discounts' => [ManageDiscountSettings::class, FeatureOverview::class],
            'blog' => [ManageContentSettings::class, FeatureOverview::class],
            'collections' => [ManageContentSettings::class, FeatureOverview::class],
            'bundles' => [ProductResource::class],
            'warehouse' => [ManageWarehouseSettings::class, FeatureOverview::class],
            'stock_journal' => [ManageWarehouseSettings::class, FeatureOverview::class],
            'stock_journal_match' => [StockMovementResource::class, ManageWarehouseSettings::class, FeatureOverview::class],
            'stocktake_open' => [StocktakeResource::class, ManageWarehouseSettings::class, FeatureOverview::class],
            'low_stock_digest' => [ManageWarehouseSettings::class, FeatureOverview::class],
            'exchange_sources' => [ExchangeSourceResource::class, ManageIntegrationSettings::class],
            'price_lists' => [PriceListResource::class, ManageB2bSettings::class],
            'api_tokens' => [ApiTokenResource::class, ManageIntegrationSettings::class],
            'companies' => [CompanyResource::class, ManageB2bSettings::class],
            'credit_payments' => [ManageOrderDeskSettings::class, ManageB2bSettings::class],
            'automation_rules' => [AutomationRuleResource::class, ManageIntegrationSettings::class],
            'certificates' => [GiftCertificateResource::class, ManageLoyaltySettings::class],
            'loyalty' => [ManageLoyaltySettings::class],
            'referral' => [ManageLoyaltySettings::class],
            'webhooks' => [WebhookEndpointResource::class, ManageIntegrationSettings::class],
            'two_factor' => [ManageSecuritySettings::class],
            'cookie_choice' => [ManageLegalSettings::class],
            'telegram' => [ManageTelegramSettings::class],
            'phone_verification' => [ManagePhoneVerificationSettings::class],
        ];
    }

    private static function serverArticle(): FixLink
    {
        return new FixLink(
            fn (): string => HelpCenter::getUrl(['article' => 'server']),
            fn (): string => __('system.fix.server', ['article' => app(HelpArticles::class)->find('server')?->title() ?? '']),
            function (): bool {
                $help = app(HelpArticles::class);
                $article = $help->find('server');

                return $help->enabled() && $article !== null && $help->canSee($article);
            },
        );
    }

    private static function cron(): FixLink
    {
        return new FixLink(
            fn (): string => route('admin.help.cron'),
            fn (): string => __('dashboard.cron.instructions'),
            // The same rights as the route (CronHelpController).
            function (): bool {
                $user = auth()->user();

                return $user instanceof User
                    && app(PermissionService::class)->allowsAny($user, 'dashboard.view', 'system.view');
            },
        );
    }

    /**
     * @param  list<class-string<Page>|class-string<resource>>  $targets
     * @return class-string<Page>|class-string<resource>|null
     */
    private static function firstAccessible(array $targets): ?string
    {
        foreach ($targets as $target) {
            if ($target::canAccess()) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @param  class-string<Page>|class-string<resource>  $target
     */
    private static function place(string $target): string
    {
        if (str_starts_with($target, 'App\\Filament\\Pages\\Settings\\')) {
            return __('system.fix.settings_page', ['page' => $target::getNavigationLabel()]);
        }

        return $target::getNavigationLabel();
    }
}
