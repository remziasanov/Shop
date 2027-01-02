<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\BlogPostStatus;
use App\Enums\CarrierCheckResult;
use App\Enums\CheckGroup;
use App\Enums\CheckStatus;
use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\CookieBannerMode;
use App\Enums\CookieCategory;
use App\Enums\ExchangePauseReason;
use App\Enums\ExchangeSourceKind;
use App\Enums\FeedBuildStatus;
use App\Enums\ImportStatus;
use App\Enums\PcntlState;
use App\Enums\ReviewStatus;
use App\Enums\StocktakeStatus;
use App\Jobs\SendOrderNotifications;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\BlogPost;
use App\Models\Collection;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\DiscountRule;
use App\Models\ExchangeSource;
use App\Models\FeedBuild;
use App\Models\GiftCertificate;
use App\Models\Import;
use App\Models\Order;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReportDay;
use App\Models\Review;
use App\Models\StockMovement;
use App\Models\Stocktake;
use App\Services\Automation\AutomationFeatures;
use App\Services\Bundles\BundleDoctor;
use App\Services\Catalog\AttributeMigrationState;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Content\ContentRunner;
use App\Services\Content\LegalPageStatus;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Integrations\Api\ApiFeatures;
use App\Services\Integrations\Api\ApiTokenExpiry;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use App\Services\Integrations\Webhooks\WebhookHealth;
use App\Services\Loyalty\LoyaltyAudit;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\ReferralFeatures;
use App\Services\Marketing\MarketingMailer;
use App\Services\Notifications\TelegramNotifier;
use App\Services\PhoneVerification\PhoneVerificationDoctor;
use App\Services\Pricing\ContractPrices;
use App\Services\Promo\AttemptScope;
use App\Services\Promo\PromoAttemptGuard;
use App\Services\Seo\IndexNowClient;
use App\Services\Seo\IndexNowQueue;
use App\Services\Telegram\Staff\StaffOrderNotifier;
use App\Services\Telegram\TelegramDoctor;
use App\Services\Users\TwoFactorOverview;
use App\Services\Variants\SkuGuard;
use App\Services\Variants\VariantAggregator;
use App\Settings\B2bSettings;
use App\Settings\ContentSettings;
use App\Settings\DeliverySettings;
use App\Settings\DiscountSettings;
use App\Settings\IntegrationSettings;
use App\Settings\LegalSettings;
use App\Settings\LoyaltySettings;
use App\Settings\MarketingSettings;
use App\Settings\NotificationSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use App\Settings\SecuritySettings;
use App\Settings\SeoSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use App\Support\TrustedHosts;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Environment report for `shop:doctor` and the «Система» page (TZ 12.4).
 * Every check is isolated: an exception becomes an «error» result.
 */
class EnvironmentChecker
{
    private const MIN_UPLOAD_BYTES = 10 * 1024 * 1024;

    /** RV-07. */
    private const MIN_REVIEW_POST_BYTES = 16 * 1024 * 1024;

    private const MIN_REVIEW_FILE_BYTES = 5 * 1024 * 1024;

    private const MIN_MEMORY_BYTES = 128 * 1024 * 1024;

    private const MIN_EXECUTION_SECONDS = 30;

    /** D-276: the journal size to warn about. */
    private const LARGE_JOURNAL_ROWS = 5_000_000;

    /** SJ-08: units of each kind compared with the journal. */
    private const JOURNAL_SAMPLE = 100;

    private const PHOTOS_SIZE_CACHE_KEY = 'system.photos_size';

    private const PHOTOS_SIZE_TTL_SECONDS = 600;

    private const EXTENSIONS = [
        'pdo_mysql', 'mbstring', 'intl', 'gd', 'zip', 'fileinfo',
        'bcmath', 'openssl', 'curl', 'xml', 'xmlwriter', 'xmlreader', 'ctype', 'tokenizer', 'dom',
    ];

    /** Extensions of the PDF library (CX-12, D-079); `dom` and `mbstring` are required, `gd` draws the images. */
    private const DOMPDF_EXTENSIONS = ['mbstring', 'dom', 'gd'];

    /**
     * @param  ?string  $phpVersion  overrides PHP_VERSION (tests)
     * @param  ?string  $phpExtraVersion  overrides PHP_EXTRA_VERSION (tests)
     */
    public function __construct(
        private readonly Heartbeat $heartbeat,
        private readonly ?string $phpVersion = null,
        private readonly ?string $phpExtraVersion = null,
    ) {}

    /**
     * @return list<CheckResult>
     */
    public function run(): array
    {
        $checks = [
            'php_version' => fn () => $this->phpVersion(),
        ];

        foreach (self::EXTENSIONS as $extension) {
            $checks['ext_'.$extension] = fn () => $this->extension($extension);
        }

        $checks += [
            'gd_webp' => fn () => $this->webp(),
            'pcntl' => fn () => $this->pcntl(),
            'storage_writable' => fn () => $this->writable('storage_writable', storage_path()),
            'cache_writable' => fn () => $this->writable('cache_writable', base_path('bootstrap/cache')),
            'storage_link' => fn () => $this->storageLink(),
            'feed_dir' => fn () => $this->creatable('feed_dir', Storage::disk('local')->path('feeds')),
            'feed_parts_dir' => fn () => $this->creatable('feed_parts_dir', Storage::disk('local')->path('feeds/tmp')),
            // WH-13, NF-182: the folders of the exchange with the accounting program.
            'exchange_in_dir' => fn () => $this->creatable('exchange_in_dir', storage_path('app/exchange/in')),
            'exchange_out_dir' => fn () => $this->creatable('exchange_out_dir', storage_path('app/exchange/out')),
            'feed_build' => fn () => $this->feedBuild(),
            'indexnow_queue' => fn () => $this->indexNowQueue(),
            'order_desk' => fn () => $this->orderDesk(),
            'delivery_connections' => fn () => $this->deliveryConnections(),
            'report_days' => fn () => $this->reportDays(),
            'report_timezone' => fn () => $this->reportTimezone(),
            'reviews' => fn () => $this->reviews(),
            'review_requests' => fn () => $this->reviewRequests(),
            'review_uploads' => fn () => $this->reviewUploads(),
            'discounts' => fn () => $this->discounts(),
            'blog' => fn () => $this->blog(),
            'collections' => fn () => $this->collectionsState(),
            'content_run' => fn () => $this->contentRun(),
            'bundles' => fn () => $this->bundles(),
            'warehouse' => fn () => $this->warehouse(),
            'stock_journal' => fn () => $this->stockJournal(),
            'stock_journal_match' => fn () => $this->stockJournalMatch(),
            'stocktake_open' => fn () => $this->stocktakeOpen(),
            'low_stock_digest' => fn () => $this->lowStockDigest(),
            'app_key' => fn () => $this->appKey(),
            'app_debug' => fn () => $this->appDebug(),
            'app_url' => fn () => $this->appUrl(),
            'app_env' => fn () => $this->appEnv(),
            'trusted_hosts' => fn () => $this->trustedHosts(),
            'session_secure' => fn () => $this->sessionSecure(),
            'client_ip' => fn () => $this->clientIp(),
            'cache_store' => fn () => $this->cacheStore(),
            'queue_connection' => fn () => $this->queueConnection(),
            'log_level' => fn () => $this->logLevel(),
            'mail_mailer' => fn () => $this->mailMailer(),
            'mail_from' => fn () => $this->mailFrom(),
            'mail_host' => fn () => $this->mailHost(),
            'marketing_mailbox' => fn () => $this->marketingMailbox(),
            'database' => fn () => $this->database(),
            'queue_pending' => fn () => $this->queuePending(),
            'queue_failed' => fn () => $this->queueFailed(),
            'scheduler' => fn () => $this->scheduler(),
            'order_notifications' => fn () => $this->orderNotifications(),
            'upload_max_filesize' => fn () => $this->uploadLimit('upload_max_filesize'),
            'post_max_size' => fn () => $this->uploadLimit('post_max_size'),
            'memory_limit' => fn () => $this->memoryLimit(),
            'max_execution_time' => fn () => $this->maxExecutionTime(),
            'exception_ignore_args' => fn () => $this->exceptionIgnoreArgs(),
            'photos_size' => fn () => $this->photosSize(),
            'legal_pages' => fn () => $this->legalPages(),
            'staff_roles' => fn () => $this->staffRoles(),
            'attribute_migration' => fn () => $this->attributeMigration(),
            'variant_skus' => fn () => $this->variantSkus(),
            'variant_aggregates' => fn () => $this->variantAggregates(),
            'dompdf' => fn () => $this->dompdf(),
        ];

        // NF-182: paused sources and imports that wait for a decision; only once the exchange was switched on.
        try {
            $exchange = app(ExchangeFeatures::class)->seen();
        } catch (Throwable) {
            $exchange = false;
        }

        if ($exchange) {
            $checks['exchange_sources'] = fn () => $this->exchangeSources();
        }

        // NF-182: expired price lists that are still assigned; only while contract prices are on.
        try {
            $contracts = app(ContractPrices::class)->enabled();
        } catch (Throwable) {
            $contracts = false;
        }

        if ($contracts) {
            $checks['price_lists'] = fn () => $this->priceLists();
        }

        // NF-182: expired and soon expiring API tokens; only once the API was switched on.
        try {
            $api = app(ApiFeatures::class)->seen();
        } catch (Throwable) {
            $api = false;
        }

        if ($api) {
            $checks['api_tokens'] = fn () => $this->apiTokens();
        }

        // NF-182: companies without a manager (only once companies were switched on) and deferred payment on while the
        // payment marks it counts the debt by are off.
        try {
            $b2b = app(B2bSettings::class);
            $companies = $b2b->companies_seen;
            $credit = $b2b->credit_enabled;
        } catch (Throwable) {
            $companies = $credit = false;
        }

        if ($companies) {
            $checks['companies'] = fn () => $this->companies();
        }

        if ($credit) {
            $checks['credit_payments'] = fn () => $this->creditPayments();
        }

        // NF-182: rules switched off by the system; only once the rules were switched on.
        try {
            $automation = app(AutomationFeatures::class)->seen();
        } catch (Throwable) {
            $automation = false;
        }

        if ($automation) {
            $checks['automation_rules'] = fn () => $this->automationRules();
        }

        // GC-03, GC-11, NF-152: only once a certificate exists. Reading the settings may itself fail on a broken
        // cache store, which the cache_store row reports; the certificate row is then left out.
        try {
            $certificates = app(CertificateFeatures::class)->used();
        } catch (Throwable) {
            $certificates = false;
        }

        if ($certificates) {
            $checks['certificates'] = fn () => $this->certificates();
        }

        try {
            $points = app(LoyaltyFeatures::class)->used();
        } catch (Throwable) {
            $points = false;
        }

        if ($points) {
            $checks['loyalty'] = fn () => $this->loyalty();
        }

        // LP-36, NF-157: the state of the three features and what «Приведи друга» lacks, once it is switched on or used.
        try {
            $invitations = app(LoyaltySettings::class)->referral_enabled || app(ReferralFeatures::class)->used();
        } catch (Throwable) {
            $invitations = false;
        }

        if ($invitations) {
            $checks['referral'] = fn () => $this->referral();
        }

        // WH-13: only once webhooks were switched on.
        try {
            $webhooks = app(IntegrationSettings::class)->webhooks_seen;
        } catch (Throwable) {
            $webhooks = false;
        }

        if ($webhooks) {
            $checks['webhooks'] = fn () => $this->webhooks();
        }

        // TF-17: only while the second step is on; nothing changes for a shop without it.
        try {
            $secondStep = app(SecuritySettings::class)->two_factor_enabled;
        } catch (Throwable) {
            $secondStep = false;
        }

        if ($secondStep) {
            $checks['two_factor'] = fn () => $this->twoFactor();
            $checks['server_time'] = fn () => $this->result('server_time', CheckStatus::Ok, now()->format('d.m.Y H:i:s T'), __('security.doctor.time_hint'));
        }

        // NF-171, CK: only for a shop that uses the choice mode or ever kept the journal.
        try {
            $legal = app(LegalSettings::class);
            $cookies = $legal->cookie_mode === CookieBannerMode::Choice || $legal->cookie_journal_seen;
        } catch (Throwable) {
            $cookies = false;
        }

        if ($cookies) {
            $checks['cookie_choice'] = fn () => $this->cookieConsent();
        }

        // TG-12: HTTPS, webhook address, pending updates, webhook errors, startapp links, work chat.
        foreach (TelegramDoctor::KEYS as $key) {
            $checks[$key] = fn () => app(TelegramDoctor::class)->check($key);
        }

        // PV-02, PV-09: the phone verification driver (the log driver in production is an error) and the last balance.
        $checks[PhoneVerificationDoctor::KEY] = fn () => app(PhoneVerificationDoctor::class)->check();

        $results = [];

        foreach ($checks as $key => $check) {
            $results[] = $this->safely($key, $check);
        }

        return $results;
    }

    /**
     * @param  Closure(): CheckResult  $check
     */
    private function safely(string $key, Closure $check): CheckResult
    {
        try {
            $result = $check();
        } catch (Throwable $e) {
            $result = $this->result($key, CheckStatus::Error, $e->getMessage());
        }

        // HN-13: the group of the row and where it is fixed; building the link is lazy, so it costs nothing here.
        return $result->placed(CheckFixes::group($key) ?? CheckGroup::Server, CheckFixes::link($result));
    }

    private function result(string $key, CheckStatus $status, string $value, ?string $hint = null): CheckResult
    {
        return new CheckResult($key, __('system.checks.'.$key), $status, $value, $hint);
    }

    private function phpVersion(): CheckResult
    {
        $version = $this->phpVersion ?? PHP_VERSION;
        $extra = $this->phpExtraVersion ?? PHP_EXTRA_VERSION;
        preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $m);
        $plain = isset($m[3]) ? "{$m[1]}.{$m[2]}.{$m[3]}" : $version;

        if (version_compare($plain, '8.3.0', '<')) {
            return $this->result('php_version', CheckStatus::Error, $version, __('system.hints.php_version'));
        }

        // D-106: below the patched release of its branch = known remotely exploitable vulnerabilities.
        $minimum = ((array) config('php_security.patched_minimum', []))[($m[1] ?? '').'.'.($m[2] ?? '')] ?? null;

        if ($minimum === null || version_compare($plain, $minimum, '>=')) {
            return $this->result('php_version', CheckStatus::Ok, $version);
        }

        $hint = __('system.hints.php_security', ['minimum' => $minimum, 'advisory' => config('php_security.advisory')]);

        // Distribution builds (version suffix, e.g. Ubuntu) backport fixes without changing the version number.
        return $extra !== ''
            ? $this->result('php_version', CheckStatus::Warning, $version.$extra, $hint.' '.__('system.hints.php_distro'))
            : $this->result('php_version', CheckStatus::Error, $version, $hint);
    }

    private function extension(string $name): CheckResult
    {
        $loaded = extension_loaded($name);

        return new CheckResult('ext_'.$name, __('system.checks.extension', ['name' => $name]),
            $loaded ? CheckStatus::Ok : CheckStatus::Error,
            $loaded ? __('system.values.enabled') : __('system.values.missing'),
            $loaded ? null : __('system.hints.extension', ['name' => $name]));
    }

    /**
     * D-214: without `pcntl` the queue worker cannot enforce a job's `$timeout`, only `retry_after` applies. What matters
     * is the CLI PHP that cron runs: `shop:doctor` checks it live, the web page shows what `shop:heartbeat` recorded
     * (the web PHP often lacks pcntl on purpose). No record yet is neutral: the cron check already flags a missing cron.
     */
    private function pcntl(): CheckResult
    {
        $state = $this->isCli() ? $this->pcntlCliState() : $this->heartbeat->cliPcntlState();

        if ($state === null) {
            return $this->result('pcntl', CheckStatus::Ok, __('system.values.no_cron_data'));
        }

        return match ($state) {
            PcntlState::Usable => $this->result('pcntl', CheckStatus::Ok, __('system.values.enabled')),
            PcntlState::Missing => $this->result('pcntl', CheckStatus::Warning, __('system.values.missing'), __('system.hints.pcntl')),
            PcntlState::Disabled => $this->result('pcntl', CheckStatus::Error, __('system.values.disabled'), __('system.hints.pcntl_disabled')),
        };
    }

    protected function isCli(): bool
    {
        return PHP_SAPI === 'cli';
    }

    protected function pcntlCliState(): PcntlState
    {
        return self::pcntlState();
    }

    /**
     * Not loaded, loaded but with the functions the worker calls in `disable_functions`
     * (`function_exists()` is false for a disabled function), or usable.
     */
    public static function pcntlState(): PcntlState
    {
        if (! extension_loaded('pcntl')) {
            return PcntlState::Missing;
        }

        foreach (['pcntl_async_signals', 'pcntl_signal', 'pcntl_alarm'] as $function) {
            if (! function_exists($function)) {
                return PcntlState::Disabled;
            }
        }

        return PcntlState::Usable;
    }

    private function webp(): CheckResult
    {
        $supported = function_exists('gd_info') && (gd_info()['WebP Support'] ?? false);

        return $this->result('gd_webp', $supported ? CheckStatus::Ok : CheckStatus::Warning,
            $supported ? __('system.values.enabled') : __('system.values.missing'),
            $supported ? null : __('system.hints.webp'));
    }

    private function writable(string $key, string $path): CheckResult
    {
        $ok = is_dir($path) && is_writable($path);

        return $this->result($key, $ok ? CheckStatus::Ok : CheckStatus::Error,
            $ok ? __('system.values.writable') : __('system.values.not_writable'),
            $ok ? null : __('system.hints.writable', ['path' => $path]));
    }

    /**
     * NF-79: a directory the application creates on the first use: ok when it, or its nearest existing parent, is writable.
     */
    private function creatable(string $key, string $path): CheckResult
    {
        $existing = $path;

        while (! file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }

        $ok = is_dir($existing) && is_writable($existing);

        return $this->result($key, $ok ? CheckStatus::Ok : CheckStatus::Error,
            $ok ? __('system.values.writable') : __('system.values.not_writable'),
            $ok ? null : __('system.hints.writable', ['path' => $path]));
    }

    private function storageLink(): CheckResult
    {
        // realpath() follows symlinks and Windows junctions alike (PHP reports a junction as neither a link nor a
        // directory). It returns false for a broken symlink but still returns the missing target of a broken junction,
        // so is_dir() on the result is required. The realpath cache would keep a removed link for minutes in FPM.
        $path = public_path('storage');
        clearstatcache(true, $path);
        $target = realpath($path);
        $ok = $target !== false && is_dir($target);

        return $this->result('storage_link', $ok ? CheckStatus::Ok : CheckStatus::Error,
            $ok ? __('system.values.exists') : __('system.values.missing'),
            $ok ? null : __('system.hints.storage_link'));
    }

    private function appKey(): CheckResult
    {
        $ok = (string) config('app.key') !== '';

        return $this->result('app_key', $ok ? CheckStatus::Ok : CheckStatus::Error,
            $ok ? __('system.values.set') : __('system.values.not_set'),
            $ok ? null : __('system.hints.app_key'));
    }

    private function appDebug(): CheckResult
    {
        if (! config('app.debug')) {
            return $this->result('app_debug', CheckStatus::Ok, __('system.values.off'));
        }

        $production = app()->environment('production');

        return $this->result('app_debug', $production ? CheckStatus::Error : CheckStatus::Warning,
            __('system.values.on'), __('system.hints.app_debug'));
    }

    private function appUrl(): CheckResult
    {
        $url = (string) config('app.url');
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (TrustedHosts::canonical() === null) {
            return $this->result('app_url', CheckStatus::Error, $url === '' ? __('system.values.not_set') : $url,
                __('system.hints.app_url_invalid'));
        }

        if ($this->isProduction() && $scheme !== 'https') {
            return $this->result('app_url', CheckStatus::Warning, $url, __('system.hints.app_url_https'));
        }

        return $this->result('app_url', CheckStatus::Ok, $url);
    }

    /**
     * A shop on a public address must run as production: other environments offer test tools to buyers, among them the
     * test delivery service (DL-15).
     */
    private function appEnv(): CheckResult
    {
        $environment = (string) app()->environment();
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $local = $host === '' || $host === 'localhost' || preg_match('/\.(localhost|local|test|invalid)$/', $host) === 1
            || preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|\[::1\])/', $host) === 1;

        return $this->isProduction() || $local
            ? $this->result('app_env', CheckStatus::Ok, $environment)
            : $this->result('app_env', CheckStatus::Warning, $environment, __('system.hints.app_env'));
    }

    private function trustedHosts(): CheckResult
    {
        $canonical = TrustedHosts::canonical();
        $hosts = $canonical === null ? [] : [$canonical, TrustedHosts::twin($canonical)];

        foreach ((array) config('shop.extra_hosts', []) as $extra) {
            if (is_string($extra) && trim($extra) !== '') {
                $hosts[] = trim($extra);
            }
        }

        return $this->result('trusted_hosts', CheckStatus::Ok,
            $hosts === [] ? __('system.values.not_set') : implode(', ', $hosts),
            __('system.hints.trusted_hosts'));
    }

    private function sessionSecure(): CheckResult
    {
        $secure = (bool) config('session.secure');

        if (! $secure && $this->isProduction()) {
            return $this->result('session_secure', CheckStatus::Warning, __('system.values.off'), __('system.hints.session_secure'));
        }

        return $this->result('session_secure', CheckStatus::Ok, $secure ? __('system.values.on') : __('system.values.off'));
    }

    /**
     * Hardening S3-1: the address the app sees for the current request. Every per-IP limit uses it; behind a hosting
     * proxy that hides the visitor it would be one shared counter, so the owner compares it with their own address.
     */
    private function clientIp(): CheckResult
    {
        // The console has no visitor (REMOTE_ADDR is empty): the value then points to the page.
        $ip = (string) request()->ip();

        return $this->result('client_ip', CheckStatus::Ok, $ip === '' ? __('system.values.client_ip_cli') : $ip, __('system.hints.client_ip'));
    }

    /** ML-08: which box advertising letters use (the address only, no password). */
    private function marketingMailbox(): CheckResult
    {
        $mailer = app(MarketingMailer::class);
        $description = $mailer->describe();

        return $this->result('marketing_mailbox', CheckStatus::Ok, __($mailer->isSeparate() ? 'system.values.marketing_separate' : 'system.values.marketing_main', $description));
    }

    private function cacheStore(): CheckResult
    {
        $store = (string) config('cache.default');
        $driver = (string) config('cache.stores.'.$store.'.driver', $store);

        if (in_array($driver, ['redis', 'memcached'], true)) {
            return $this->result('cache_store', CheckStatus::Error, $store, __('system.hints.cache_store'));
        }

        return $this->result('cache_store', CheckStatus::Ok, $store);
    }

    private function queueConnection(): CheckResult
    {
        $connection = (string) config('queue.default');

        if ($connection !== 'database') {
            return $this->result('queue_connection', CheckStatus::Warning, $connection, __('system.hints.queue_connection'));
        }

        return $this->result('queue_connection', CheckStatus::Ok, $connection);
    }

    private function logLevel(): CheckResult
    {
        $level = $this->logChannelLevel();

        if ($this->isProduction() && in_array(strtolower($level), ['debug', 'info', 'notice'], true)) {
            return $this->result('log_level', CheckStatus::Warning, $level, __('system.hints.log_level'));
        }

        return $this->result('log_level', CheckStatus::Ok, $level);
    }

    private function logChannelLevel(): string
    {
        $default = (string) config('logging.default');
        $channel = $default === 'stack'
            ? (string) (config('logging.channels.stack.channels')[0] ?? 'single')
            : $default;

        return (string) config('logging.channels.'.$channel.'.level', 'debug');
    }

    private function mailMailer(): CheckResult
    {
        $mailer = (string) config('mail.default');

        if ($this->isProduction() && in_array($mailer, ['log', 'array'], true)) {
            return $this->result('mail_mailer', CheckStatus::Warning, $mailer, __('system.hints.mail_mailer'));
        }

        return $this->result('mail_mailer', CheckStatus::Ok, $mailer);
    }

    private function mailFrom(): CheckResult
    {
        $from = trim((string) config('mail.from.address'));

        if ($from === '') {
            return $this->result('mail_from', $this->isProduction() ? CheckStatus::Error : CheckStatus::Warning,
                __('system.values.not_set'), __('system.hints.mail_from'));
        }

        return $this->result('mail_from', CheckStatus::Ok, $from);
    }

    private function mailHost(): CheckResult
    {
        if (config('mail.default') !== 'smtp') {
            return $this->result('mail_host', CheckStatus::Ok, __('system.values.not_required'));
        }

        $host = trim((string) config('mail.mailers.smtp.host'));

        if ($host === '') {
            return $this->result('mail_host', CheckStatus::Error, __('system.values.not_set'), __('system.hints.mail_host'));
        }

        return $this->result('mail_host', CheckStatus::Ok, $host);
    }

    private function isProduction(): bool
    {
        return app()->environment('production');
    }

    private function database(): CheckResult
    {
        $connection = DB::connection();
        $connection->getPdo();
        $driver = $connection->getDriverName();

        if ($driver === 'sqlite') {
            return $this->result('database', CheckStatus::Ok,
                'SQLite '.$connection->selectOne('select sqlite_version() as v')->v,
                __('system.hints.sqlite'));
        }

        $version = (string) $connection->selectOne('select version() as v')->v;
        $isMariaDb = stripos($version, 'mariadb') !== false;
        $label = self::databaseLabel($driver, $version);
        $number = preg_match('/\d+\.\d+(\.\d+)?/', $version, $m) ? $m[0] : '0';
        $ok = $isMariaDb || version_compare($number, '8.0', '>=');

        return $this->result('database', $ok ? CheckStatus::Ok : CheckStatus::Warning,
            $label.' '.$version,
            $ok ? null : __('system.hints.mysql_version'));
    }

    /**
     * Human-readable engine name derived from the driver and `version()` string.
     */
    public static function databaseLabel(string $driver, string $version): string
    {
        return match (true) {
            $driver === 'sqlite' => 'SQLite',
            $driver === 'mariadb', stripos($version, 'mariadb') !== false => 'MariaDB',
            $driver === 'mysql' => 'MySQL',
            default => $driver,
        };
    }

    private function queuePending(): CheckResult
    {
        if (! Schema::hasTable('jobs')) {
            return $this->result('queue_pending', CheckStatus::Error, __('system.values.no_table'), __('system.hints.migrate'));
        }

        return $this->result('queue_pending', CheckStatus::Ok, (string) DB::table('jobs')->count());
    }

    private function queueFailed(): CheckResult
    {
        if (! Schema::hasTable('failed_jobs')) {
            return $this->result('queue_failed', CheckStatus::Error, __('system.values.no_table'), __('system.hints.migrate'));
        }

        $count = DB::table('failed_jobs')->count();

        return $this->result('queue_failed', $count > 0 ? CheckStatus::Warning : CheckStatus::Ok, (string) $count,
            $count > 0 ? __('system.hints.failed_jobs') : null);
    }

    /**
     * NF-79: the last build of the YML feed.
     */
    private function feedBuild(): CheckResult
    {
        if (! app(MarketingSettings::class)->feed_enabled) {
            return $this->result('feed_build', CheckStatus::Ok, __('system.values.off'));
        }

        $build = FeedBuild::query()->latest('id')->first();

        if ($build === null) {
            return $this->result('feed_build', CheckStatus::Warning, __('system.values.never'), __('system.hints.cron'));
        }

        $failed = $build->status === FeedBuildStatus::Failed;

        return $this->result('feed_build', $failed || $build->status === FeedBuildStatus::Skipped ? CheckStatus::Warning : CheckStatus::Ok,
            $build->status->label().', '.$build->started_at->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i'),
            $build->error);
    }

    /**
     * NF-79: the IndexNow queue.
     */
    private function indexNowQueue(): CheckResult
    {
        if (! app(MarketingSettings::class)->indexnow_enabled) {
            return $this->result('indexnow_queue', CheckStatus::Ok, __('system.values.off'));
        }

        $paused = app(IndexNowClient::class)->pausedUntil() !== null;

        return $this->result('indexnow_queue', $paused ? CheckStatus::Warning : CheckStatus::Ok,
            (string) app(IndexNowQueue::class)->pending(), $paused ? __('system.hints.indexnow_paused') : null);
    }

    /**
     * AH-09: the last connection check of the services and of the address hints that are switched on; nothing is asked.
     */
    private function deliveryConnections(): CheckResult
    {
        $features = app(DeliveryFeatures::class);
        $carriers = app(CarrierManager::class);
        $lines = [];
        $status = CheckStatus::Ok;

        foreach ($carriers->enabledCodes() as $code) {
            if ($features->carriers()) {
                $lines[] = $code->label().': '.CarrierCheckResult::Ok->label();
            }
        }

        $hints = app(DeliverySettings::class);

        if ($hints->address_hints_enabled) {
            $result = CarrierCheckResult::tryFrom((string) ($hints->hints_check['result'] ?? ''));
            $status = $result === CarrierCheckResult::Ok ? $status : CheckStatus::Warning;
            $lines[] = __('system.values.hints').': '.($result?->label() ?? __('system.values.never'));
        }

        return $this->result('delivery_connections', $status, $lines === [] ? __('system.values.off') : implode(', ', $lines));
    }

    /**
     * NF-86: the features of TZ section 37 that are switched on.
     */
    private function orderDesk(): CheckResult
    {
        $settings = app(OrderDeskSettings::class);
        $enabled = array_keys(array_filter([
            'reports' => $settings->reports_enabled,
            'manual_order' => $settings->manual_order_enabled,
            'payments' => $settings->payments_enabled,
            'tracking' => $settings->tracking_enabled,
            'saved_views' => $settings->saved_views_enabled,
            'manager_field' => $settings->manager_field_enabled,
        ]));

        return $this->result('order_desk', CheckStatus::Ok, $enabled === []
            ? __('system.values.off')
            : implode(', ', array_map(fn (string $feature): string => __('order_desk.features.'.$feature), $enabled)));
    }

    /**
     * NF-86: days of the sales aggregates that wait to be recalculated and the last recalculation; days that failed and
     * back off (RP-07) are a warning.
     */
    private function reportDays(): CheckResult
    {
        if (! app(OrderDeskSettings::class)->reports_enabled) {
            return $this->result('report_days', CheckStatus::Ok, __('system.values.off'));
        }

        $computed = ReportDay::query()->max('computed_at');

        $value = __('system.values.report_days', [
            'count' => ReportDay::query()->whereNotNull('dirty_at')->count(),
            'last' => $computed === null ? __('system.values.never') : Carbon::parse($computed)->format('d.m.Y H:i'),
        ]);

        $failing = ReportDay::query()->where('failed_attempts', '>', 0)->count();

        if ($failing === 0) {
            return $this->result('report_days', CheckStatus::Ok, $value);
        }

        return $this->result('report_days', CheckStatus::Warning, $value.'; '.__('system.values.report_days_failing', [
            'count' => $failing,
            'retry' => Carbon::parse(ReportDay::query()->where('failed_attempts', '>', 0)->min('retry_after'))->format('d.m.Y H:i'),
        ]), __('system.hints.report_days_failing'));
    }

    /**
     * RP-03, NF-86: the aggregates are only right in the time zone they were calculated in.
     */
    private function reportTimezone(): CheckResult
    {
        $settings = app(OrderDeskSettings::class);
        $stored = $settings->reports_timezone;

        if (! $settings->reports_enabled || $stored === null) {
            return $this->result('report_timezone', CheckStatus::Ok, $settings->reports_enabled ? __('system.values.never') : __('system.values.off'));
        }

        $current = (string) config('app.timezone');

        return $this->result('report_timezone', $stored === $current ? CheckStatus::Ok : CheckStatus::Warning, $stored,
            $stored === $current ? null : __('system.hints.report_timezone', ['timezone' => $current]));
    }

    /**
     * NF-94: reviews and, while on, how many wait for moderation.
     */
    private function reviews(): CheckResult
    {
        if (! app(ReviewSettings::class)->enabled) {
            return $this->result('reviews', CheckStatus::Ok, __('system.values.off'));
        }

        return $this->result('reviews', CheckStatus::Ok, __('system.values.reviews_pending', [
            'count' => Review::query()->where('status', ReviewStatus::Pending->value)->count(),
        ]));
    }

    /**
     * NF-94, RV-28: the last review reminder.
     */
    private function reviewRequests(): CheckResult
    {
        $settings = app(ReviewSettings::class);

        if (! $settings->enabled || ! $settings->requests_enabled) {
            return $this->result('review_requests', CheckStatus::Ok, __('system.values.off'));
        }

        $last = Order::query()->max('review_request_sent_at');

        return $this->result('review_requests', CheckStatus::Ok,
            $last === null ? __('system.values.never') : Carbon::parse($last)->format('d.m.Y H:i'));
    }

    /**
     * RV-07: three photos of 5 MB each have to fit into one request.
     */
    private function reviewUploads(): CheckResult
    {
        $settings = app(ReviewSettings::class);

        if (! $settings->enabled || ! $settings->photos_enabled) {
            return $this->result('review_uploads', CheckStatus::Ok, __('system.values.off'));
        }

        $post = $this->iniValue('post_max_size');
        $file = $this->iniValue('upload_max_filesize');
        $postBytes = $this->toBytes($post);
        $fileBytes = $this->toBytes($file);
        // -1 and 0 mean unlimited.
        $low = ($postBytes > 0 && $postBytes < self::MIN_REVIEW_POST_BYTES) || ($fileBytes > 0 && $fileBytes < self::MIN_REVIEW_FILE_BYTES);

        return $this->result('review_uploads', $low ? CheckStatus::Warning : CheckStatus::Ok,
            'post_max_size='.$post.', upload_max_filesize='.$file, $low ? __('system.hints.review_uploads') : null);
    }

    /**
     * NF-94: the switch of the automatic discounts and the rules in force now.
     */
    private function discounts(): CheckResult
    {
        $value = __('system.values.discount_rules', ['count' => DiscountRule::query()->effective()->count()]);

        return $this->result('discounts', CheckStatus::Ok,
            app(DiscountSettings::class)->enabled ? $value : __('system.values.off').'; '.$value);
    }

    /** NF-103: the switch of the blog, the published and the scheduled articles. */
    private function blog(): CheckResult
    {
        if (! app(ContentSettings::class)->blog_enabled) {
            return $this->result('blog', CheckStatus::Ok, __('system.values.off'));
        }

        return $this->result('blog', CheckStatus::Ok, __('system.values.blog_posts', [
            'visible' => BlogPost::query()->visible()->count(),
            'scheduled' => BlogPost::query()->where('status', BlogPostStatus::Published->value)->where('published_at', '>', now())->count(),
        ]));
    }

    /** NF-103: the switch of the collections and how many are visible now. */
    private function collectionsState(): CheckResult
    {
        if (! app(ContentSettings::class)->collections_enabled) {
            return $this->result('collections', CheckStatus::Ok, __('system.values.off'));
        }

        $now = now();

        return $this->result('collections', CheckStatus::Ok, __('system.values.collections_active', [
            'count' => Collection::query()->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
                ->count(),
        ]));
    }

    /** NF-99: the last `shop:content` run; it runs every 10 minutes while a feature is on. */
    private function contentRun(): CheckResult
    {
        $content = app(ContentSettings::class);

        if (! $content->blog_enabled && ! $content->collections_enabled) {
            return $this->result('content_run', CheckStatus::Ok, __('system.values.off'));
        }

        $last = app(ContentRunner::class)->lastRun();

        if ($last === null) {
            return $this->result('content_run', CheckStatus::Warning, __('system.values.never'), __('system.hints.cron'));
        }

        $stale = $last->lt(now()->subMinutes(30));

        return $this->result('content_run', $stale ? CheckStatus::Warning : CheckStatus::Ok,
            $last->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i'), $stale ? __('system.hints.cron') : null);
    }

    private function automationRules(): CheckResult
    {
        $disabled = AutomationRule::query()->whereNotNull('disabled_reason')->count();
        $text = __('system.values.automation_rules', ['count' => $disabled]);

        return $disabled === 0
            ? $this->result('automation_rules', CheckStatus::Ok, $text)
            : $this->result('automation_rules', CheckStatus::Warning, $text, __('system.hints.automation_rules'));
    }

    private function priceLists(): CheckResult
    {
        $expired = PriceList::query()->whereDate('valid_until', '<', ContractPrices::today())
            ->where(fn (Builder $query) => $query
                ->whereIn('id', Customer::query()->whereNotNull('price_list_id')->select('price_list_id'))
                ->orWhereIn('id', CustomerCompany::query()->whereNotNull('price_list_id')->select('price_list_id')))
            ->count();
        $text = __('system.values.price_lists', ['count' => $expired]);

        return $expired === 0
            ? $this->result('price_lists', CheckStatus::Ok, $text)
            : $this->result('price_lists', CheckStatus::Warning, $text, __('system.hints.price_lists'));
    }

    private function apiTokens(): CheckResult
    {
        $active = ApiToken::query()->whereNull('revoked_at')->whereNotNull('expires_at');
        $expired = (clone $active)->where('expires_at', '<=', now())->count();
        $expiring = (clone $active)->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays(ApiTokenExpiry::DAYS_BEFORE))->count();
        $text = __('system.values.api_tokens', ['expired' => $expired, 'expiring' => $expiring, 'days' => ApiTokenExpiry::DAYS_BEFORE]);

        return $expired + $expiring === 0
            ? $this->result('api_tokens', CheckStatus::Ok, $text)
            : $this->result('api_tokens', CheckStatus::Warning, $text, __('system.hints.api_tokens'));
    }

    /** CO-04: a company that is not archived keeps an active manager. */
    private function companies(): CheckResult
    {
        $orphans = CustomerCompany::query()->whereNull('archived_at')
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw('1'))->from('company_members')
                ->whereColumn('company_members.customer_company_id', 'customer_companies.id')
                ->where('company_members.role', CompanyRole::Owner->value)
                ->where('company_members.status', CompanyMemberStatus::Active->value))
            ->count();
        $text = __('system.values.companies', ['count' => $orphans]);

        return $orphans === 0
            ? $this->result('companies', CheckStatus::Ok, $text)
            : $this->result('companies', CheckStatus::Warning, $text, __('system.hints.companies'));
    }

    /** CR-01: the debt is counted by the payment marks; the settings pages refuse this pair, a manual edit does not. */
    private function creditPayments(): CheckResult
    {
        return app(OrderDeskSettings::class)->payments_enabled
            ? $this->result('credit_payments', CheckStatus::Ok, __('system.values.credit_payments_ok'))
            : $this->result('credit_payments', CheckStatus::Warning, __('system.values.credit_payments_off'), __('system.hints.credit_payments'));
    }

    /** NF-142: the invariants of the bundles and of their snapshots in the orders. */
    private function exchangeSources(): CheckResult
    {
        $paused = ExchangeSource::query()->whereNotNull('paused_at')->where('pause_reason', ExchangePauseReason::Failures->value)->count();
        $waiting = Import::query()->where('status', ImportStatus::AwaitingDecision->value)->count();
        $unreadable = ExchangeSource::query()->where('kind', ExchangeSourceKind::Url->value)->get()
            ->reject(fn (ExchangeSource $source): bool => $source->isReadable())->count();
        $text = __('system.values.exchange_sources', ['paused' => $paused, 'waiting' => $waiting, 'unreadable' => $unreadable]);

        return $paused + $waiting + $unreadable === 0
            ? $this->result('exchange_sources', CheckStatus::Ok, $text)
            : $this->result('exchange_sources', CheckStatus::Warning, $text, __('system.hints.exchange_sources'));
    }

    private function bundles(): CheckResult
    {
        $report = app(BundleDoctor::class)->run();

        if (! $report['cards']) {
            return $this->result('bundles', CheckStatus::Ok, __('system.values.bundles_none'));
        }

        if ($report['problems'] === []) {
            return $this->result('bundles', CheckStatus::Ok, __('system.values.bundles_ok'));
        }

        $lines = [];

        foreach ($report['problems'] as $key => $found) {
            $lines[] = trim(__('system.values.bundles_problem.'.$key).' '.implode(', ', array_filter($found)));
        }

        return $this->result('bundles', CheckStatus::Warning, implode('; ', $lines), __('system.hints.bundles'));
    }

    /**
     * GC-03, GC-11, NF-152: a sample of 200 balances against the journal, one code must decrypt (a changed APP_KEY
     * breaks every code), the failed attempts and the liabilities.
     */
    private function certificates(): CheckResult
    {
        $ids = GiftCertificate::query()->inRandomOrder()->limit(200)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $broken = app(CertificateAudit::class)->broken($ids);

        if ($broken !== []) {
            return $this->result('certificates', CheckStatus::Error, __('system.values.certificates_broken', ['numbers' => implode(', ', array_slice($broken, 0, 5))]), __('system.hints.certificates'));
        }

        // NF-152: what the orders say they were paid with certificates against the journal.
        $orders = app(CertificateAudit::class)->brokenOrders(Order::withTrashed()->whereNotNull('gift_certificate_id')->inRandomOrder()->limit(200)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        if ($orders !== []) {
            return $this->result('certificates', CheckStatus::Error, __('system.values.certificates_orders_broken', ['numbers' => implode(', ', array_slice($orders, 0, 5))]), __('system.hints.certificates'));
        }

        $sample = GiftCertificate::query()->listed()->orderByDesc('id')->first();

        if ($sample !== null) {
            // With APP_PREVIOUS_KEYS the copy still decrypts after a key change, but the code is no longer found.
            try {
                $codes = app(CertificateCode::class);
                $found = hash_equals((string) GiftCertificate::query()->whereKey($sample->id)->value('code_hash'), $codes->hash($codes->decrypt($sample)));
            } catch (Throwable) {
                $found = false;
            }

            if (! $found) {
                return $this->result('certificates', CheckStatus::Error, __('system.values.certificates_key'), __('system.hints.certificates_key'));
            }
        }

        $failures = app(PromoAttemptGuard::class)->siteFailures();

        if ($failures >= AttemptScope::SITE_WARNING) {
            return $this->result('certificates', CheckStatus::Warning, __('system.values.certificates_guessing', ['count' => $failures]), __('system.hints.certificates_guessing'));
        }

        $owed = (string) GiftCertificate::query()->owed()->sum('balance');

        return $this->result('certificates', CheckStatus::Ok, __('system.values.certificates_ok', ['money' => Money::format(Money::fromRubles($owed))]));
    }

    /** NF-152: a sample of 200 accounts and orders against the journal of points. */
    private function loyalty(): CheckResult
    {
        $audit = app(LoyaltyAudit::class);
        $broken = [
            ...$audit->broken(DB::table('loyalty_accounts')->inRandomOrder()->limit(200)->pluck('customer_id')->map(fn (mixed $id): int => (int) $id)->all()),
            ...$audit->brokenOrders(DB::table('orders')->where('points_discount', '>', 0)->inRandomOrder()->limit(200)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()),
        ];

        if ($broken !== []) {
            return $this->result('loyalty', CheckStatus::Error, __('system.values.loyalty_broken', ['numbers' => implode(', ', array_slice($broken, 0, 5))]), __('system.hints.loyalty'));
        }

        $owed = (int) DB::table('loyalty_accounts')->sum(DB::raw('balance + pending'));

        return $this->result('loyalty', CheckStatus::Ok, __('system.values.loyalty_ok', ['points' => $owed]));
    }

    private function referral(): CheckResult
    {
        $settings = app(LoyaltySettings::class);
        $features = app(ReferralFeatures::class);
        $broken = app(LoyaltyAudit::class)->brokenReferrals(DB::table('loyalty_referrals')->whereIn('status', LoyaltyAudit::paidStates())
            ->inRandomOrder()->limit(200)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        if ($broken !== []) {
            return $this->result('referral', CheckStatus::Error, __('system.values.loyalty_broken', ['numbers' => implode(', ', array_slice($broken, 0, 5))]), __('system.hints.loyalty'));
        }

        $state = __('system.values.referral_state', [
            'certificates' => __('system.values.'.($settings->certificates_enabled ? 'on' : 'off')),
            'points' => __('system.values.'.($settings->points_enabled ? 'on' : 'off')),
            'referral' => __('system.values.'.($settings->referral_enabled ? 'on' : 'off')),
        ]);
        $missing = $settings->referral_enabled ? $features->missing() : [];

        return $missing === []
            ? $this->result('referral', CheckStatus::Ok, $state)
            : $this->result('referral', CheckStatus::Warning, $state.' '.__('loyalty.settings.referral_missing', ['list' => implode('; ', array_map(fn (string $key): string => __('loyalty.settings.referral_needs.'.$key), $missing))]), __('system.hints.referral'));
    }

    /** NF-112: the features of stage 29 that are switched on. */
    private function warehouse(): CheckResult
    {
        $settings = app(WarehouseSettings::class);
        $on = [];

        foreach (['journal' => $settings->journal_enabled, 'receiving' => $settings->receiving_enabled, 'stocktaking' => $settings->stocktaking_enabled, 'low_stock' => $settings->low_stock_enabled, 'returns' => $settings->returns_enabled] as $tab => $enabled) {
            if ($enabled) {
                $on[] = __('warehouse.settings.tabs.'.$tab);
            }
        }

        return $this->result('warehouse', CheckStatus::Ok, $on === [] ? __('system.values.off') : implode(', ', $on));
    }

    /** NF-112, D-276: the size of the journal and the date of its oldest row. */
    private function stockJournal(): CheckResult
    {
        $count = StockMovement::query()->count();

        if ($count === 0) {
            return $this->result('stock_journal', CheckStatus::Ok, __('system.values.journal_empty'));
        }

        $oldest = StockMovement::query()->orderBy('created_at')->orderBy('id')->value('created_at');
        $large = $count > self::LARGE_JOURNAL_ROWS;

        return $this->result('stock_journal', $large ? CheckStatus::Warning : CheckStatus::Ok,
            __('system.values.journal', ['count' => $count, 'date' => Carbon::parse($oldest)->format('d.m.Y')]),
            $large ? __('system.hints.stock_journal') : null);
    }

    /**
     * SJ-08: the last journal row of a unit equals its figures, checked for up to 200 random units. Cards with variants
     * are aggregates and are left out.
     */
    private function stockJournalMatch(): CheckResult
    {
        $checked = 0;
        $wrong = [];
        $products = Product::query()->where('has_variants', false)
            ->whereExists(fn ($query) => $query->from('stock_movements')->whereColumn('stock_movements.product_id', 'products.id')->where('stock_movements.is_variant_row', false))
            ->inRandomOrder()->limit(self::JOURNAL_SAMPLE)->get(['id', 'sku', 'stock_qty', 'reserved_qty'])->keyBy('id');
        $variants = ProductVariant::query()
            ->whereExists(fn ($query) => $query->from('stock_movements')->whereColumn('stock_movements.variant_id', 'product_variants.id'))
            ->inRandomOrder()->limit(self::JOURNAL_SAMPLE)->get(['id', 'sku', 'stock_qty', 'reserved_qty'])->keyBy('id');

        foreach (['product_id' => $products, 'variant_id' => $variants] as $column => $units) {
            if ($units->isEmpty()) {
                continue;
            }

            $latest = StockMovement::query()->selectRaw('MAX(id) as id')
                ->whereIn($column, $units->modelKeys())
                ->when($column === 'product_id', fn ($query) => $query->where('is_variant_row', false))
                ->groupBy($column)
                ->pluck('id');

            foreach (StockMovement::query()->whereKey($latest->all())->get() as $movement) {
                $unit = $units->get($movement->{$column});

                if ($unit === null) {
                    continue;
                }

                $checked++;

                if ($movement->stock_after !== $unit->stock_qty || $movement->reserved_after !== $unit->reserved_qty) {
                    $wrong[] = $unit->sku;
                }
            }
        }

        if ($wrong === []) {
            return $this->result('stock_journal_match', CheckStatus::Ok, __('system.values.journal_match', ['checked' => $checked]));
        }

        return $this->result('stock_journal_match', CheckStatus::Warning,
            __('system.values.journal_mismatch', ['count' => count($wrong), 'checked' => $checked, 'items' => implode(', ', array_slice($wrong, 0, 5))]),
            __('system.hints.stock_journal_match'));
    }

    /** NF-112: a stocktake that was started and not posted. */
    private function stocktakeOpen(): CheckResult
    {
        $open = Stocktake::query()->where('status', '!=', StocktakeStatus::Posted->value)->orderBy('id')->first();

        if ($open === null) {
            return $this->result('stocktake_open', CheckStatus::Ok, __('system.values.no'));
        }

        return $this->result('stocktake_open', CheckStatus::Ok, __('system.values.stocktake_open', [
            'number' => $open->number,
            'days' => (int) ($open->created_at?->diffInDays(now()) ?? 0),
        ]));
    }

    /** NF-112: the day of the last «low stock» digest. */
    private function lowStockDigest(): CheckResult
    {
        $settings = app(WarehouseSettings::class);

        if (! $settings->low_stock_enabled) {
            return $this->result('low_stock_digest', CheckStatus::Ok, __('system.values.off'));
        }

        return $this->result('low_stock_digest', CheckStatus::Ok, $settings->low_stock_digest_sent_on === null
            ? __('system.values.never')
            : Carbon::parse($settings->low_stock_digest_sent_on)->format('d.m.Y'));
    }

    /**
     * HN-04: whether anybody learns about a new order: the shop's e-mail addresses, the Telegram work chat or a personal
     * message of a staff member (the channels of {@see SendOrderNotifications}).
     */
    public function orderNotificationsReach(): bool
    {
        $settings = app(NotificationSettings::class);

        return ($settings->notify_shop_email && array_filter($settings->notify_emails) !== [])
            || (app(TelegramNotifier::class)->isEnabled() && $settings->notify_shop_telegram)
            || app(StaffOrderNotifier::class)->personalRecipients()->isNotEmpty();
    }

    /** HN-02: the three mail rows of this report are all «OK». */
    public function mailReady(): bool
    {
        foreach ([$this->mailMailer(), $this->mailFrom(), $this->mailHost()] as $row) {
            if ($row->status !== CheckStatus::Ok) {
                return false;
            }
        }

        return true;
    }

    private function orderNotifications(): CheckResult
    {
        $reached = $this->orderNotificationsReach();

        return new CheckResult('order_notifications', __('help.doctor.label'),
            $reached ? CheckStatus::Ok : CheckStatus::Warning,
            $reached ? __('help.doctor.ok') : __('help.doctor.nobody'),
            $reached ? null : __('help.doctor.hint'));
    }

    private function scheduler(): CheckResult
    {
        $last = $this->heartbeat->lastRun();

        if ($last === null) {
            return $this->result('scheduler', CheckStatus::Warning, __('system.values.never'), __('system.hints.cron'));
        }

        $stale = $this->heartbeat->isStale();

        return $this->result('scheduler', $stale ? CheckStatus::Warning : CheckStatus::Ok,
            $last->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i:s'),
            $stale ? __('system.hints.cron') : null);
    }

    private function legalPages(): CheckResult
    {
        $pending = app(LegalPageStatus::class)->pendingTitles();

        if ($pending === []) {
            return $this->result('legal_pages', CheckStatus::Ok, __('system.values.legal_done'));
        }

        return $this->result('legal_pages', CheckStatus::Warning, __('system.values.legal_template'),
            __('system.hints.legal_pages', ['pages' => implode(', ', $pending)]));
    }

    /**
     * WH-13: cURL with HTTPS, paused and disabled addresses, messages that wait too long, unreadable secrets, contacts
     * sent without the policy mark, overflowed queues.
     */
    private function webhooks(): CheckResult
    {
        $protocols = function_exists('curl_version') ? (curl_version()['protocols'] ?? []) : [];

        if (! in_array('https', $protocols, true)) {
            return $this->result('webhooks', CheckStatus::Error, __('system.values.no_https'), __('system.hints.outbound_https'));
        }

        $state = app(WebhookHealth::class)->get();
        $lines = [];

        foreach (['paused', 'disabled', 'stale', 'unreadable', 'contacts_no_policy', 'overflow'] as $key) {
            if ($state[$key] > 0) {
                $lines[] = __('integrations.webhooks.doctor.'.$key, ['count' => $state[$key]]);
            }
        }

        return $lines === []
            ? $this->result('webhooks', CheckStatus::Ok, __('integrations.webhooks.doctor.ok', ['count' => $state['endpoints']]))
            : $this->result('webhooks', CheckStatus::Warning, implode('; ', $lines));
    }

    /**
     * TF-17: unreadable secrets, administrators without a code, a single administrator.
     */
    private function twoFactor(): CheckResult
    {
        $data = app(TwoFactorOverview::class)->get();

        if ($data['unreadable'] > 0) {
            return $this->result('two_factor', CheckStatus::Warning, __('security.doctor.unreadable', ['count' => $data['unreadable']]));
        }

        if ($data['admins_configured'] === 0) {
            return $this->result('two_factor', CheckStatus::Warning, __('security.doctor.no_admin_configured'), __('security.doctor.hint_single_admin'));
        }

        if ($data['admins'] === 1) {
            return $this->result('two_factor', CheckStatus::Warning, __('security.doctor.single_admin'), __('security.doctor.hint_single_admin'));
        }

        return $this->result('two_factor', CheckStatus::Ok, __('security.doctor.ok', ['count' => $data['configured']]));
    }

    /**
     * CK: the choice mode without its banner, pasted code left in the default category, journal lines whose text is gone.
     */
    private function cookieConsent(): CheckResult
    {
        $legal = app(LegalSettings::class);
        $warnings = [];

        if ($legal->cookie_mode === CookieBannerMode::Choice) {
            $seo = app(SeoSettings::class);

            if (! $legal->cookie_banner_enabled) {
                $warnings[] = __('cookies.doctor.banner_off');
            }

            if ((trim((string) $seo->head_code) !== '' && $seo->head_code_category === CookieCategory::Analytics)
                || (trim((string) $seo->body_code) !== '' && $seo->body_code_category === CookieCategory::Analytics)) {
                $warnings[] = __('cookies.doctor.code');
            }
        }

        $missing = DB::table('cookie_consents')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('cookie_consent_texts')->whereColumn('cookie_consent_texts.hash', 'cookie_consents.text_hash'))
            ->count();

        if ($missing > 0) {
            $warnings[] = __('cookies.doctor.texts_missing', ['count' => $missing]);
        }

        return $warnings === []
            ? $this->result('cookie_choice', CheckStatus::Ok, __('cookies.doctor.ok'))
            : $this->result('cookie_choice', CheckStatus::Warning, implode('; ', $warnings), __('cookies.doctor.hint'));
    }

    /**
     * RB-14: at least one active administrator and every user has a role.
     */
    private function staffRoles(): CheckResult
    {
        $label = __('roles.doctor.label');
        $adminRoleId = DB::table('roles')->where('code', 'admin')->value('id');
        $admins = $adminRoleId === null ? 0 : DB::table('users')->where('is_active', true)->where('role_id', $adminRoleId)->count();

        if ($admins === 0) {
            return new CheckResult('staff_roles', $label, CheckStatus::Error, __('roles.doctor.no_admin'), __('roles.doctor.hint_no_admin'));
        }

        $withoutRole = DB::table('users')->whereNull('role_id')->count();

        if ($withoutRole > 0) {
            return new CheckResult('staff_roles', $label, CheckStatus::Error, __('roles.doctor.no_role', ['count' => $withoutRole]), __('roles.doctor.hint_no_role'));
        }

        return new CheckResult('staff_roles', $label, CheckStatus::Ok, __('roles.doctor.ok'));
    }

    /**
     * FL-04: a warning while the migration flag is not set (storefront filters are off), even if nothing is left in JSON.
     */
    private function attributeMigration(): CheckResult
    {
        $state = app(AttributeMigrationState::class);

        if (! $state->isMigrated()) {
            $progress = $state->current();
            $value = $progress !== null
                ? __('attributes.migration.pending').' ('.__('attributes.migration.progress', ['done' => $progress['done'], 'total' => $progress['total']]).')'
                : __('attributes.migration.pending');

            return $this->result('attribute_migration', CheckStatus::Warning, $value, __('system.hints.attribute_migration'));
        }

        return $this->result('attribute_migration', CheckStatus::Ok, __('attributes.migration.done'));
    }

    /**
     * D-079, CX-12: the PDF library needs the extensions mbstring, dom and gd, a writable font cache (storage/fonts) and
     * a version of the library that is installed.
     */
    private function dompdf(): CheckResult
    {
        $missing = array_values(array_filter(self::DOMPDF_EXTENSIONS, fn (string $name): bool => ! extension_loaded($name)));

        if ($missing !== []) {
            return $this->result('dompdf', CheckStatus::Error, __('system.values.missing').': '.implode(', ', $missing),
                __('system.hints.dompdf_extensions', ['names' => implode(', ', $missing)]));
        }

        $fonts = (string) config('dompdf.options.font_cache', storage_path('fonts'));

        if (! is_dir($fonts) || ! is_writable($fonts)) {
            return $this->result('dompdf', CheckStatus::Error, __('system.values.not_writable').': '.$fonts,
                __('system.hints.dompdf_fonts', ['path' => $fonts]));
        }

        $version = InstalledVersions::isInstalled('dompdf/dompdf') ? InstalledVersions::getPrettyVersion('dompdf/dompdf') : null;

        if ($version === null) {
            return $this->result('dompdf', CheckStatus::Error, __('system.values.missing'), __('system.hints.dompdf_library'));
        }

        return $this->result('dompdf', CheckStatus::Ok, 'dompdf '.$version);
    }

    /**
     * VR-04, D-087: an article used by both a product and a variant (a race between two writes).
     */
    private function variantSkus(): CheckResult
    {
        $collisions = app(SkuGuard::class)->collisions();

        if ($collisions === []) {
            return $this->result('variant_skus', CheckStatus::Ok, __('variants.doctor.skus_ok'));
        }

        return $this->result('variant_skus', CheckStatus::Error, __('variants.doctor.skus_found', ['count' => count($collisions)]),
            __('variants.doctor.skus_hint', ['skus' => implode(', ', array_slice($collisions, 0, 10))]));
    }

    /**
     * VR-06: stock and price aggregates of cards that differ from their variants (`shop:variants-rollup` fixes them).
     */
    private function variantAggregates(): CheckResult
    {
        $rows = app(VariantAggregator::class)->discrepancies(200);

        if ($rows === []) {
            return $this->result('variant_aggregates', CheckStatus::Ok, __('variants.doctor.aggregates_ok'));
        }

        $cards = count(array_unique(array_column($rows, 'product_id')));

        return $this->result('variant_aggregates', CheckStatus::Warning, __('variants.doctor.aggregates_found', ['count' => $cards]),
            __('variants.doctor.aggregates_hint'));
    }

    private function uploadLimit(string $key): CheckResult
    {
        $raw = $this->iniValue($key);
        $bytes = $this->toBytes($raw);
        // -1 and 0 (post_max_size) mean unlimited.
        $low = $bytes > 0 && $bytes < self::MIN_UPLOAD_BYTES;

        return $this->result($key, $low ? CheckStatus::Warning : CheckStatus::Ok, $raw,
            $low ? __('system.hints.upload_limit') : null);
    }

    private function maxExecutionTime(): CheckResult
    {
        $seconds = (int) $this->iniValue('max_execution_time');
        $low = $seconds > 0 && $seconds < self::MIN_EXECUTION_SECONDS;

        return $this->result('max_execution_time', $low ? CheckStatus::Warning : CheckStatus::Ok, (string) $seconds,
            $low ? __('system.hints.max_execution_time') : null);
    }

    /**
     * NF-15, RE-hardening 2: with `zend.exception_ignore_args` off every logged stack trace prints the argument values
     * of the calls (a phone number fits), so production should have it on.
     */
    private function exceptionIgnoreArgs(): CheckResult
    {
        $raw = strtolower(trim($this->iniValue('zend.exception_ignore_args')));
        $off = in_array($raw, ['', '0', 'off', 'false', 'no'], true);

        return $this->result('exception_ignore_args', $this->isProduction() && $off ? CheckStatus::Warning : CheckStatus::Ok,
            __('system.values.'.($off ? 'off' : 'on')),
            $this->isProduction() && $off ? __('system.hints.exception_ignore_args') : null);
    }

    private function memoryLimit(): CheckResult
    {
        $raw = $this->iniValue('memory_limit');
        $bytes = $this->toBytes($raw);
        $low = $bytes !== -1 && $bytes < self::MIN_MEMORY_BYTES;

        return $this->result('memory_limit', $low ? CheckStatus::Warning : CheckStatus::Ok, $raw,
            $low ? __('system.hints.memory_limit') : null);
    }

    protected function iniValue(string $key): string
    {
        return (string) ini_get($key);
    }

    private function toBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function photosSize(): CheckResult
    {
        /** @var array{bytes: int, at: int} $cached */
        $cached = Cache::remember(self::PHOTOS_SIZE_CACHE_KEY, self::PHOTOS_SIZE_TTL_SECONDS, fn (): array => [
            'bytes' => $this->directorySize(storage_path('app/public/products')),
            'at' => now()->timestamp,
        ]);

        $time = Carbon::createFromTimestamp($cached['at'])->setTimezone((string) config('app.timezone'))->format('H:i');

        return $this->result('photos_size', CheckStatus::Ok,
            $this->humanSize($cached['bytes']).' ('.__('system.values.calculated_at', ['time' => $time]).')');
    }

    private function directorySize(string $dir): int
    {
        $bytes = 0;

        if (is_dir($dir)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->isFile()) {
                    $bytes += $file->getSize();
                }
            }
        }

        return $bytes;
    }

    private function humanSize(int $bytes): string
    {
        $units = array_values((array) __('system.units'));
        $i = 0;
        $size = (float) $bytes;

        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) $bytes : number_format($size, 1, ',', ' ')).' '.$units[$i];
    }
}
