<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PromoTargetType;
use App\Events\ImportFinished;
use App\Events\OrderChangedForReports;
use App\Events\OrderCreated;
use App\Events\OrderItemsChanged;
use App\Events\OrderStatusChanged;
use App\Http\Controllers\Admin\StaffLogoutController;
use App\Http\Middleware\EnsureStaffSecurity;
use App\Http\Middleware\EnsureTelegramStaff;
use App\Listeners\ApplyShopNameToMail;
use App\Listeners\DispatchAutomationRules;
use App\Listeners\MarkReportDayDirty;
use App\Listeners\PublishOrderWebhooks;
use App\Listeners\TrackStaffSignIn;
use App\Models\Category;
use App\Models\DiscountRule;
use App\Models\DiscountRuleTarget;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use App\Services\Automation\AutomationContext;
use App\Services\B2b\Credit\CreditService;
use App\Services\Blog\BlogPosts;
use App\Services\Blog\Contracts\BlogPosts as BlogPostsContract;
use App\Services\Bundles\BundleAggregator;
use App\Services\Catalog\CategoryTree;
use App\Services\Collections\CollectionScope as CollectionScopeService;
use App\Services\Collections\Contracts\CollectionScope;
use App\Services\Consent\ConsentState;
use App\Services\Content\HtmlSanitizer;
use App\Services\Content\MenuService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Import\DnsHostResolver;
use App\Services\Import\HostResolver;
use App\Services\Integrations\Exchange\ExchangeImports;
use App\Services\Integrations\Exchange\ExchangeJournal;
use App\Services\Marketing\Composers\CartReminderComposer;
use App\Services\Marketing\Composers\ChainComposer;
use App\Services\Marketing\Composers\MailingComposer;
use App\Services\Marketing\ConsentTexts;
use App\Services\Marketing\MarketingComposers;
use App\Services\Marketing\RefusalMemory;
use App\Services\Media\ImageProcessor;
use App\Services\Notifications\MailRecipients;
use App\Services\PhoneVerification\GatewayFactory;
use App\Services\PhoneVerification\PhoneVerificationGateway;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Pricing\PriceRuleRepository;
use App\Services\Reports\ReturnsUsedMark;
use App\Services\Sales\CartAvailability;
use App\Services\Segments\SegmentReferences;
use App\Services\Settings\Stage36Functions;
use App\Services\Stock\StockJournal;
use App\Services\Telegram\MiniApp\MiniAppConfig;
use App\Services\Themes\ActiveTheme;
use App\Services\Themes\FontRegistry;
use App\Services\Themes\ThemeRegistry;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffSecurityContext;
use App\Services\Users\StaffSessions;
use App\Services\Variants\VariantAggregator;
use App\Settings\B2bSettings;
use App\Settings\DiscountSettings;
use App\Settings\GeneralSettings;
use App\Settings\PhoneVerificationSettings;
use App\Settings\ReengagementSettings;
use App\Settings\TelegramSettings;
use App\Support\ClientIpKey;
use App\Support\SanitizingFailedJobProvider;
use App\Support\TelegramMode;
use App\View\Composers\StorefrontComposer;
use App\View\Composers\ThemeComposer;
use Filament\Auth\Http\Controllers\LogoutController as FilamentLogoutController;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Validated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use Spatie\LaravelSettings\Events\SettingsSaved;

class AppServiceProvider extends ServiceProvider
{
    public const DATE_FORMAT = 'd.m.Y';

    public const DATE_TIME_FORMAT = 'd.m.Y H:i';

    public const TIME_FORMAT = 'H:i';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The message kinds of TZ section 41 register their composers here.
        $this->app->singleton(MarketingComposers::class);
        // ML-07: what one queue worker run has seen refused.
        $this->app->singleton(RefusalMemory::class);
        $this->app->afterResolving(MarketingComposers::class, function (MarketingComposers $composers, $app): void {
            $composers->register($app->make(CartReminderComposer::class));
            $composers->register($app->make(ChainComposer::class));
            $composers->register($app->make(MailingComposer::class));
        });

        $this->app->singleton(CategoryTree::class);
        // DL-02: one registry of drivers.
        $this->app->singleton(CarrierManager::class);
        $this->app->singleton(MailRecipients::class);
        // NF-15, D-206: the failed-jobs table keeps no bound values of a QueryException (APP_DEBUG off).
        $this->app->extend('queue.failer', fn ($failer, $app) => $failer::class === DatabaseUuidFailedJobProvider::class
            ? new SanitizingFailedJobProvider($app['db'], (string) $app['config']['queue.failed.database'], (string) $app['config']['queue.failed.table'])
            : $failer);
        $this->app->singleton(PriceRuleRepository::class);
        $this->app->singleton(PriceChangeContext::class);
        // Holds the deferred-refresh state of bulk variant operations (VR-06).
        $this->app->singleton(VariantAggregator::class);
        // SJ-05: keeps the context of a running import for the journal rows written inside it.
        $this->app->scoped(StockJournal::class);
        // RT-16: the returns mark is read once per request or job.
        $this->app->scoped(ReturnsUsedMark::class);
        // CK-04: one object per request decides about the consent cookie.
        $this->app->scoped(ConsentState::class);
        // BN-14: one collector per request or job, so a step refreshes its bundles together.
        $this->app->scoped(BundleAggregator::class);
        $this->app->scoped(SegmentReferences::class);
        $this->app->singleton(HtmlSanitizer::class);
        $this->app->singleton(PermissionService::class);
        // Stage 35: what the current login request knows.
        $this->app->scoped(StaffSecurityContext::class);
        $this->app->singleton(ImageProcessor::class);
        $this->app->singleton(StorefrontComposer::class);
        // Themes (stage 20): the registries are read once, the active theme is resolved once per request.
        $this->app->singleton(ThemeRegistry::class);
        $this->app->singleton(FontRegistry::class);
        $this->app->singleton(ActiveTheme::class);
        $this->app->singleton(ThemeComposer::class);
        $this->app->bind(HostResolver::class, DnsHostResolver::class);
        // Stage 36: one list of the functions that can be switched on per application (tests override it).
        $this->app->singleton(Stage36Functions::class);
        // CO-04: one reading of the memberships per request.
        $this->app->singleton(CompanyAccess::class);
        // NF-176: one instance per request, so a checkout submit shares its account lookup.
        $this->app->scoped(CreditService::class);
        $this->app->scoped(AutomationContext::class);
        // PB-03: page blocks get articles and collections through these two interfaces.
        $this->app->bind(BlogPostsContract::class, BlogPosts::class);
        $this->app->bind(CollectionScope::class, CollectionScopeService::class);
        // PV-02: the provider chosen in «Настройки → Подтверждение телефона» (tests bind a stub with app()->instance()).
        $this->app->bind(PhoneVerificationGateway::class, fn ($app): PhoneVerificationGateway => GatewayFactory::forSettings($app->make(PhoneVerificationSettings::class)));
        // CA-32: the admin sign-out must not end a customer session of the same browser.
        $this->app->bind(FilamentLogoutController::class, StaffLogoutController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // NF-02: N+1 problems fail loudly in development and tests, never in production.
        Model::preventLazyLoading(! $this->app->isProduction());
        // Mass assignment of a guarded attribute (e.g. `stock_qty`) must not be dropped in silence outside production.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // `optimize` (every deploy) refills the caches that `optimize:clear` emptied, so no visitor pays for them.
        $this->optimizes(optimize: 'shop:warm-cache', key: 'shop');

        // TG-04: Telegram sends updates from a few addresses.
        RateLimiter::for('telegram-webhook', fn (Request $request): Limit => Limit::perMinute(120)->by(ClientIpKey::of($request->ip())));

        // TM-13: every /tg endpoint has its own bucket per IP (a shared one let the phone polling or a busy moment of one
        // mobile network starve the session call). Telegram clients of one carrier share an address, so the caps are
        // generous but finite: the session call verifies a signature, the others only read or write one row.
        foreach (['session' => 60, 'write-access' => 20, 'phone' => 40, 'leave' => 20, 'start' => 60] as $name => $perMinute) {
            RateLimiter::for('tg-'.$name, fn (Request $request): Limit => Limit::perMinute($perMinute)->by(ClientIpKey::of($request->ip())));
        }

        // AH-03: 30 suggestions a minute and 300 an hour per session and per client network.
        RateLimiter::for('address-hints', function (Request $request): array {
            $session = $request->hasSession() ? $request->session()->getId() : '';
            $network = ClientIpKey::of($request->ip());

            return [
                Limit::perMinute(30)->by('s1:'.$session),
                Limit::perHour(300)->by('s60:'.$session),
                Limit::perMinute(30)->by('n1:'.$network),
                Limit::perHour(300)->by('n60:'.$network),
            ];
        });

        // WL-09: 30 toggles a minute per client network; in the Mini App also per Telegram user.
        RateLimiter::for('favorites-toggle', function (Request $request): array {
            $respond = fn (Request $request, array $headers) => response()->json(['message' => __('wishlist.errors.throttled')], 429, $headers);
            $limits = [Limit::perMinute(30)->by('net:'.ClientIpKey::of($request->ip()))->response($respond)];
            $telegramUser = $request->hasSession() ? TelegramMode::telegramUserId($request->session()) : null;

            if ($telegramUser !== null) {
                $limits[] = Limit::perMinute(30)->by('tg:'.$telegramUser)->response($respond);
            }

            return $limits;
        });

        $this->configureFilamentFormats();
        $this->forceCanonicalUrl();
        $this->hideExceptionArguments();

        // A queue worker lives longer than a request: re-read the category tree from the cache per job.
        // CO-04: a worker never reuses the memberships read for an earlier job.
        Queue::before(function (): void {
            app(CompanyAccess::class)->flush();
        });

        Queue::looping(function (): void {
            $this->app->make(CategoryTree::class)->forgetMemo();
            $this->app->make(PriceRuleRepository::class)->forgetMemo();
            $this->app->make(PermissionService::class)->flush();
        });

        // RB-04: the per-request permission memo never outlives a request.
        Event::listen(RequestHandled::class, fn () => $this->app->make(PermissionService::class)->flush());
        Event::listen(MessageSending::class, ApplyShopNameToMail::class);

        // IX-10: the journal of the exchange follows its imports; no query for any other one.
        Event::listen(ImportFinished::class, function (ImportFinished $event): void {
            if (ExchangeImports::isAutomatic($event->import)) {
                $this->app->make(ExchangeJournal::class)->finished($event->import);
            }
        });
        // RP-07: a change of a request marks its day of the sales reports.
        foreach ([OrderChangedForReports::class, OrderCreated::class, OrderStatusChanged::class, OrderItemsChanged::class] as $event) {
            Event::listen($event, [MarkReportDayDirty::class, 'onOrderChange']);
            // WH-03: webhook messages; nothing while webhooks are off.
            Event::listen($event, [PublishOrderWebhooks::class, 'onOrderChange']);
        }
        // AR-05: the automation rules; 0 queries while none listens.
        foreach ([OrderCreated::class, OrderStatusChanged::class, OrderItemsChanged::class] as $event) {
            Event::listen($event, [DispatchAutomationRules::class, 'onOrderChange']);
        }
        // NF-15, D-226: an error of this send is masked by the exact recipient.
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            app(MailRecipients::class)->remember($event->message);
        });

        // The theme head partial is also printed by the error pages, which must render without the settings or the
        // database (SF-07): it gets the theme from ThemeComposer only, so the storefront composer skips it.
        // TM-01: neither does the light entry page of the Mini App (no catalog SQL before the session exists).
        View::composer('storefront.*', fn (ViewContract $view) => in_array($view->name(), ['storefront.partials.theme-head', 'storefront.telegram.entry'], true)
            ? null
            : $this->app->make(StorefrontComposer::class)->compose($view));
        // TH-05: `$theme` and the theme assets for the storefront and the error pages.
        View::composer(['storefront.*', 'errors.*'], ThemeComposer::class);

        // LJ-03, LJ-13, TF-11: the staff guards at sign-in.
        Event::listen(Login::class, [TrackStaffSignIn::class, 'signedIn']);
        Event::listen(Failed::class, [TrackStaffSignIn::class, 'failed']);
        Event::listen(Validated::class, [TrackStaffSignIn::class, 'validated']);
        // A new password of a staff member ends the sessions they had (LJ-13).
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                $this->app->make(StaffSessions::class)->end($event->user);
            }
        });
        // TF-09: the download routes of Filament outside the admin path are admin routes too.
        $this->app->booted(fn () => Route::pushMiddlewareToGroup('filament.actions', EnsureStaffSecurity::class));

        // TS-05: a Livewire update of the «Рабочее место» runs the staff check of its page again (TS-02).
        Livewire::addPersistentMiddleware([EnsureTelegramStaff::class]);

        // TM-09: the cached base of the «Открыть в Telegram» links follows the Telegram settings.
        Event::listen(SettingsSaved::class, function (SettingsSaved $event): void {
            if ($event->settings instanceof TelegramSettings) {
                (new MiniAppConfig($event->settings))->rememberSiteLinkBase();
            }
        });

        // QO-01, NF-176: the storefront asks the general settings (loaded anyway) whether the quick order exists at all.
        Event::listen(SettingsSaved::class, function (SettingsSaved $event): void {
            if (! $event->settings instanceof B2bSettings) {
                return;
            }

            $general = app(GeneralSettings::class);

            if ($general->quick_order_storefront !== $event->settings->quick_order_enabled
                || $general->credit_storefront !== $event->settings->credit_enabled) {
                $general->quick_order_storefront = $event->settings->quick_order_enabled;
                // CR-01, NF-176: the same for the deferred payment.
                $general->credit_storefront = $event->settings->credit_enabled;
                $general->save();
            }
        });

        $this->forgetCartFlagOnChanges();
        $this->keepDiscountRulesFresh();
        $this->versionConsentPage();

        // NF-12: passwords of at least 10 characters everywhere (user form, password reset).
        Password::defaults(fn () => Password::min(10));
    }

    /**
     * NF-15, D-206: in production stack traces never print call arguments (a phone number fits): `zend.exception_ignore_args`
     * is INI_ALL, so the application enforces it itself instead of depending on the php.ini of the host.
     */
    public function hideExceptionArguments(): void
    {
        if ($this->app->isProduction()) {
            ini_set('zend.exception_ignore_args', '1');
        }
    }

    /**
     * D-057: in production every generated absolute URL (canonical, Open Graph, sitemap, cached fragments) is built
     * from APP_URL, never from the Host header of whichever request happened to come first.
     */
    public function forceCanonicalUrl(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        $url = trim((string) config('app.url'));

        if (parse_url($url, PHP_URL_HOST) === null || parse_url($url, PHP_URL_HOST) === false) {
            return;
        }

        URL::forceRootUrl($url);

        if (str_starts_with(strtolower($url), 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * DS-13: every change of a rule or of the discount settings starts a new version of the cached rules; a deleted
     * category or product takes its target with it (DS-04).
     */
    private function keepDiscountRulesFresh(): void
    {
        $bump = fn () => $this->app->make(DiscountRuleRepository::class)->bump();

        foreach ([DiscountRule::class, DiscountRuleTarget::class] as $model) {
            $model::saved($bump);
            $model::deleted($bump);
        }

        Event::listen(SettingsSaved::class, function (SettingsSaved $event) use ($bump): void {
            if ($event->settings instanceof DiscountSettings) {
                $bump();
            }
        });

        $drop = function (PromoTargetType $type, int $id) use ($bump): void {
            if (DiscountRuleTarget::query()->where('target_type', $type)->where('target_id', $id)->delete() > 0) {
                $bump();
            }
        };

        Category::deleted(fn (Category $category) => $drop(PromoTargetType::Category, (int) $category->id));
        Product::forceDeleted(fn (Product $product) => $drop(PromoTargetType::Product, (int) $product->id));
    }

    /**
     * SB-08: editing the text of the consent page makes a new version of the consent wording at once.
     */
    private function versionConsentPage(): void
    {
        Page::updated(function (Page $page): void {
            if ($page->wasChanged(['title', 'content', 'blocks']) && app(ReengagementSettings::class)->consent_page_id === $page->id) {
                app(ConsentTexts::class)->sync();
            }
        });
    }

    /**
     * The "cart exists in the shop" flag of the header (SF-01) depends on sales settings, categories and the
     * sales mode of products; drop the cached value when one of them changes.
     */
    private function forgetCartFlagOnChanges(): void
    {
        $forget = fn () => $this->app->make(CartAvailability::class)->forget();

        Event::listen(SettingsSaved::class, $forget);

        // Cached storefront menus (NF-04) depend on categories and on the legal/general settings.
        $forgetMenus = fn () => $this->app->make(MenuService::class)->flush();

        Event::listen(SettingsSaved::class, $forgetMenus);
        Category::saved($forgetMenus);
        Category::deleted($forgetMenus);
        Category::saved($forget);
        Category::deleted($forget);
        Product::saved(function (Product $product) use ($forget): void {
            if ($product->wasRecentlyCreated || $product->wasChanged(['sales_mode', 'is_active'])) {
                $forget();
            }
        });
        Product::deleted($forget);
    }

    /**
     * Russian date/time display formats for the admin panel (AD-01): ДД.ММ.ГГГГ ЧЧ:ММ.
     */
    private function configureFilamentFormats(): void
    {
        Table::configureUsing(fn (Table $table) => $table
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT)
            ->defaultTimeDisplayFormat(self::TIME_FORMAT)
            ->defaultCurrency('rub')
            ->defaultNumberLocale('ru'));

        Schema::configureUsing(fn (Schema $schema) => $schema
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT)
            ->defaultTimeDisplayFormat(self::TIME_FORMAT)
            ->defaultCurrency('rub')
            ->defaultNumberLocale('ru'));

        DateTimePicker::configureUsing(fn (DateTimePicker $picker) => $picker
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT)
            ->defaultTimeDisplayFormat(self::TIME_FORMAT));
    }
}
