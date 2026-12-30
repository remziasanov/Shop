<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\CertificateController;
use App\Http\Controllers\Admin\CertificateOrderController;
use App\Http\Controllers\Admin\CookieBannerPreviewController;
use App\Http\Controllers\Admin\CronHelpController;
use App\Http\Controllers\Admin\ExportDownloadController;
use App\Http\Controllers\Admin\ImportFileDownloadController;
use App\Http\Controllers\Admin\ImportProcessNextController;
use App\Http\Controllers\Admin\ImportTemplateController;
use App\Http\Controllers\Admin\OrderPdfController;
use App\Http\Controllers\Admin\OrderPrintController;
use App\Http\Controllers\Admin\PromoLinkQrController;
use App\Http\Controllers\Admin\ReturnStatementController;
use App\Http\Controllers\Admin\ShipmentLabelController;
use App\Http\Controllers\Storefront\Account\AccountController;
use App\Http\Controllers\Storefront\Account\AddressController;
use App\Http\Controllers\Storefront\Account\BonusesController;
use App\Http\Controllers\Storefront\Account\BuyingAsController;
use App\Http\Controllers\Storefront\Account\CancelStockSubscriptionController;
use App\Http\Controllers\Storefront\Account\CertificatesController;
use App\Http\Controllers\Storefront\Account\CompaniesController;
use App\Http\Controllers\Storefront\Account\CompanyController;
use App\Http\Controllers\Storefront\Account\CompanyInvitationController;
use App\Http\Controllers\Storefront\Account\ContractPricesController;
use App\Http\Controllers\Storefront\Account\CreditController;
use App\Http\Controllers\Storefront\Account\EmailConfirmationController;
use App\Http\Controllers\Storefront\Account\ExportController;
use App\Http\Controllers\Storefront\Account\LoginController;
use App\Http\Controllers\Storefront\Account\LogoutController;
use App\Http\Controllers\Storefront\Account\MarketingPreferenceController;
use App\Http\Controllers\Storefront\Account\NotificationController;
use App\Http\Controllers\Storefront\Account\OrderBlankController;
use App\Http\Controllers\Storefront\Account\OrderHistoryController;
use App\Http\Controllers\Storefront\Account\PasswordResetController;
use App\Http\Controllers\Storefront\Account\PhoneVerificationController;
use App\Http\Controllers\Storefront\Account\ProfileController;
use App\Http\Controllers\Storefront\Account\RegisterController;
use App\Http\Controllers\Storefront\Account\ReviewsController;
use App\Http\Controllers\Storefront\Account\SecurityController;
use App\Http\Controllers\Storefront\Account\TelegramLinkController;
use App\Http\Controllers\Storefront\Account\WholesaleApplicationController;
use App\Http\Controllers\Storefront\AddressSuggestController;
use App\Http\Controllers\Storefront\AgeGateController;
use App\Http\Controllers\Storefront\BlogController;
use App\Http\Controllers\Storefront\BlogFeedController;
use App\Http\Controllers\Storefront\CartController;
use App\Http\Controllers\Storefront\CatalogController;
use App\Http\Controllers\Storefront\CheckoutController;
use App\Http\Controllers\Storefront\CollectionController;
use App\Http\Controllers\Storefront\CookieConsentController;
use App\Http\Controllers\Storefront\FeedController;
use App\Http\Controllers\Storefront\GiftCardController;
use App\Http\Controllers\Storefront\HomeController;
use App\Http\Controllers\Storefront\IndexNowKeyController;
use App\Http\Controllers\Storefront\LlmsTxtController;
use App\Http\Controllers\Storefront\ManifestController;
use App\Http\Controllers\Storefront\OrderThanksController;
use App\Http\Controllers\Storefront\PageController;
use App\Http\Controllers\Storefront\PickupPointsController;
use App\Http\Controllers\Storefront\PriceListController;
use App\Http\Controllers\Storefront\ProductCardsController;
use App\Http\Controllers\Storefront\ProductController;
use App\Http\Controllers\Storefront\PromoLinkController;
use App\Http\Controllers\Storefront\QuickOrderController;
use App\Http\Controllers\Storefront\ReferralLinkController;
use App\Http\Controllers\Storefront\ReviewController;
use App\Http\Controllers\Storefront\RobotsController;
use App\Http\Controllers\Storefront\SearchController;
use App\Http\Controllers\Storefront\SearchSuggestController;
use App\Http\Controllers\Storefront\SitemapController;
use App\Http\Controllers\Storefront\Telegram\StaffWorkplaceController;
use App\Http\Controllers\Storefront\Telegram\TelegramCabinetController;
use App\Http\Controllers\Storefront\Telegram\TelegramEntryController;
use App\Http\Controllers\Storefront\ThemePreviewController;
use App\Http\Controllers\Storefront\UnsubscribeController;
use App\Http\Controllers\Storefront\ViewerPreviewController;
use App\Http\Controllers\Storefront\WishlistController;
use App\Http\Controllers\Telegram\TelegramWebhookController;
use App\Http\Middleware\EnsureAddressHints;
use App\Http\Middleware\EnsureBlogEnabled;
use App\Http\Middleware\EnsureCertificatePage;
use App\Http\Middleware\EnsureCollectionsEnabled;
use App\Http\Middleware\EnsureCompanies;
use App\Http\Middleware\EnsureCredit;
use App\Http\Middleware\EnsureQuickOrder;
use App\Http\Middleware\EnsureReviewsEnabled;
use App\Http\Middleware\EnsureStaffSecurity;
use App\Http\Middleware\EnsureTelegramStaff;
use App\Http\Middleware\RequireWarehouseFeature;
use App\Http\Middleware\StorefrontOpen;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// robots.txt and the manifest are public, cacheable files: no session, cookies or CSRF token (nothing is set on a fetch).
$statelessMiddleware = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
];

// TG-04: the bot webhook. Outside the web group (no session, cookies or CSRF, not subject to «Магазин закрыт»); the
// secret header is the authentication, the limit is 120 requests per minute per IP.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:telegram-webhook')
    ->name('telegram.webhook');

Route::get('/', HomeController::class)->name('home');

// SF-82: robots.txt from the SEO settings; sitemap.xml is a static file written by shop:sitemap (this route is the fallback).
Route::get('/robots.txt', RobotsController::class)->name('robots')->withoutMiddleware($statelessMiddleware);
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

// FD-11, FD-26: the product feed and llms.txt, public files without a session or cookies.
Route::get('/feeds/yml.xml', FeedController::class)->middleware('throttle:60,1')->name('feed.yml')->withoutMiddleware($statelessMiddleware);
Route::get('/llms.txt', LlmsTxtController::class)->name('llms')->withoutMiddleware($statelessMiddleware);
// FD-16: the IndexNow key file, also in closed mode; after the fixed *.txt routes so it cannot shadow them.
Route::get('/{key}.txt', IndexNowKeyController::class)->where('key', '[a-f0-9]{32}')->middleware('throttle:30,1')->name('indexnow.key')
    ->withoutMiddleware([...$statelessMiddleware, StorefrontOpen::class]);

// MB-20: the web app manifest of the installable shop (404 while the setting is off).
Route::get('/manifest.webmanifest', ManifestController::class)->name('pwa.manifest')->withoutMiddleware($statelessMiddleware);

Route::get('/catalog', [CatalogController::class, 'index'])->name('catalog.index');
Route::get('/catalog/{slug}', [CatalogController::class, 'category'])->name('catalog.category');
Route::get('/product/{slug}', [ProductController::class, 'show'])->name('product.show');
// RV-27: the refusal of review reminders works while reviews are off as well — a message already sent keeps its link
// (RV-01, PM-22).
Route::get('/reviews/unsubscribe/{uuid}', [ReviewController::class, 'unsubscribePage'])->middleware('throttle:30,1')->name('reviews.unsubscribe');
// RFC 8058: mail clients post here without a CSRF token; the signature of the address is the proof.
Route::post('/reviews/unsubscribe/{uuid}', [ReviewController::class, 'unsubscribe'])->middleware('throttle:30,1')->name('reviews.unsubscribe.store')
    ->withoutMiddleware(PreventRequestForgery::class);
Route::post('/reviews/resubscribe/{uuid}', [ReviewController::class, 'resubscribe'])->middleware('throttle:30,1')->name('reviews.resubscribe');

// SB-07: the refusal of advertising mail works whatever the switches say.
Route::get('/unsubscribe/{uuid}/email', [UnsubscribeController::class, 'show'])->middleware('throttle:30,1')->name('marketing.unsubscribe');
// RFC 8058: mail services post here without a CSRF token; the signature of the address is the proof.
Route::post('/unsubscribe/{uuid}/email', [UnsubscribeController::class, 'store'])->middleware('throttle:30,1')->name('marketing.unsubscribe.store')
    ->withoutMiddleware(PreventRequestForgery::class);

// Reviews (TZ section 38): 404 while they are off (RV-01).
Route::middleware(EnsureReviewsEnabled::class)->group(function (): void {
    Route::get('/product/{slug}/reviews', [ReviewController::class, 'index'])->middleware('throttle:30,1')->name('reviews.fragment');
    Route::post('/product/{slug}/reviews', [ReviewController::class, 'store'])->name('reviews.store');
    Route::get('/product/{slug}/reviews/login', [ReviewController::class, 'login'])->name('reviews.login');
    Route::get('/product/{slug}/reviews/confirm', [ReviewController::class, 'confirm'])->name('reviews.confirm');
    Route::post('/product/{slug}/reviews/confirm', [ReviewController::class, 'confirmStore'])->name('reviews.confirm.store');
    Route::post('/product/{slug}/reviews/confirm/resend', [ReviewController::class, 'resend'])->middleware('throttle:10,1')->name('reviews.confirm.resend');
    // RV-04, RV-27: signed addresses, excluded from robots.
    Route::get('/reviews/order/{uuid}', [ReviewController::class, 'order'])->middleware('throttle:30,1')->name('reviews.order');
    Route::post('/reviews/order/{uuid}', [ReviewController::class, 'orderStore'])->name('reviews.order.store');
});
Route::get('/page/{slug}', [PageController::class, 'show'])->name('page.show');

// Blog (stage 28, TZ section 39): 404 while it is off (BL-01). The fixed addresses come before `/blog/{slug}`.
Route::middleware(EnsureBlogEnabled::class)->prefix('blog')->group(function () use ($statelessMiddleware): void {
    // BL-20: a public file without a session or cookies.
    Route::get('/rss.xml', BlogFeedController::class)->middleware('throttle:60,1,blog-rss')->name('blog.rss')->withoutMiddleware($statelessMiddleware);
    Route::get('/', [BlogController::class, 'index'])->name('blog.index');
    Route::get('/rubric/{slug}', [BlogController::class, 'rubric'])->name('blog.rubric');
    Route::get('/{slug}', [BlogController::class, 'show'])->name('blog.show');
});
// ---- Stage 28: collections (CL-01) ----
Route::middleware(EnsureCollectionsEnabled::class)->group(function (): void {
    Route::get('/collections', [CollectionController::class, 'index'])->name('collections.index');
    Route::get('/collections/{slug}', [CollectionController::class, 'show'])->name('collections.show');
});
// ---- /Stage 28: collections ----
Route::get('/search', SearchController::class)->name('search');
Route::get('/search/suggest', SearchSuggestController::class)->middleware('throttle:60,1')->name('search.suggest');

// Recently viewed cards (RL-07, D-224): a private HTML fragment, 30 requests a minute per client network.
Route::get('/products/cards', ProductCardsController::class)->middleware('throttle:30,1')->name('products.cards');

// Favorites (WL-04, WL-06, D-220): private answers, not in the sitemap. The toggle limit is per client network, in the
// Mini App also per Telegram user (WL-09).
Route::get('/favorites', [WishlistController::class, 'index'])->name('favorites');
Route::post('/favorites/toggle', [WishlistController::class, 'toggle'])->middleware('throttle:favorites-toggle')->name('favorites.toggle');
Route::get('/favorites/state', [WishlistController::class, 'state'])->name('favorites.state');

// Age gate (stage 8, TZ 16): the answers of the overlay; both work as plain links / forms without JavaScript.
Route::post('/age-gate/confirm', [AgeGateController::class, 'confirm'])->middleware('throttle:60,1')->name('age-gate.confirm');

// CK-06, CK-07: the cookie choice; 404 unless the banner with categories works.
Route::get('/cookie-settings', [CookieConsentController::class, 'show'])->middleware('throttle:60,1,cookie-settings')->name('cookie-settings');
Route::post('/cookie-consent', [CookieConsentController::class, 'store'])->middleware('throttle:20,1,cookie-consent')->name('cookie-consent');
Route::post('/cookie-consent/page', [CookieConsentController::class, 'storeFromPage'])->middleware('throttle:20,1,cookie-consent')->name('cookie-consent.page');
Route::get('/age-gate/decline', [AgeGateController::class, 'decline'])->name('age-gate.decline');

// Telegram Mini App of the customer (stage 17, TZ 29): `/tg` is the address of the menu button and of every web_app
// button. Not indexed, not in the sitemap. The pages after the entry are the usual storefront routes in the Telegram mode.
Route::prefix('tg')->group(function (): void {
    Route::get('/', [TelegramEntryController::class, 'show'])->name('tg.entry');
    Route::post('/session', [TelegramEntryController::class, 'session'])->middleware('throttle:tg-session')->name('tg.session');
    Route::post('/leave', [TelegramEntryController::class, 'leave'])->middleware('throttle:tg-leave')->name('tg.leave');
    Route::get('/start', [TelegramEntryController::class, 'start'])->middleware('throttle:tg-start')->name('tg.start');
    Route::post('/write-access', [TelegramEntryController::class, 'writeAccess'])->middleware('throttle:tg-write-access')->name('tg.write-access');
    Route::get('/phone', [TelegramEntryController::class, 'phone'])->middleware('throttle:tg-phone')->name('tg.phone');
    Route::get('/me', [TelegramCabinetController::class, 'me'])->name('tg.me');
    Route::get('/about', [TelegramCabinetController::class, 'about'])->name('tg.about');
});

// «Рабочее место» for staff (stage 18, TS-05): only the guard `telegram_staff` opens it, never the admin guard; the middleware
// checks the link, the user and `orders.view` on every request. Not indexed (`/tg*` is excluded in robots.txt).
Route::prefix('tg/staff')->middleware([EnsureTelegramStaff::class, 'throttle:240,1'])->group(function (): void {
    Route::get('/', [StaffWorkplaceController::class, 'home'])->name('tg.staff.home');
    Route::get('/orders/{order}', [StaffWorkplaceController::class, 'order'])->whereNumber('order')->name('tg.staff.order');
});

// Customer account (stage 9, TZ 17): registration with an e-mail code, sign-in by password or code, password reset,
// profile. The pages carry personal data and one-time flows: private, not indexed. `customer.login` is also the target
// of the «войдите» links and of the redirects of hidden sections (CG-04, CG-06). Limits (CA-12) live in the services.
Route::prefix('account')->middleware('account.private')->group(function (): void {
    Route::middleware('customer.guest')->group(function (): void {
        Route::get('/register', [RegisterController::class, 'show'])->name('customer.register');
        Route::post('/register', [RegisterController::class, 'store'])->name('customer.register.store');
        Route::get('/confirm', [EmailConfirmationController::class, 'show'])->name('customer.confirm');
        Route::post('/confirm', [EmailConfirmationController::class, 'store'])->name('customer.confirm.store');
        Route::post('/confirm/resend', [EmailConfirmationController::class, 'resend'])->name('customer.confirm.resend');

        Route::get('/login', [LoginController::class, 'show'])->name('customer.login');
        Route::post('/login', [LoginController::class, 'store'])->name('customer.login.store');
        Route::post('/login/code', [LoginController::class, 'sendCode'])->name('customer.login.send-code');
        Route::get('/login/code', [LoginController::class, 'showCode'])->name('customer.login.code');
        Route::post('/login/code/verify', [LoginController::class, 'verifyCode'])->name('customer.login.verify');
        Route::post('/login/code/resend', [LoginController::class, 'resendCode'])->name('customer.login.resend');

        Route::get('/password/forgot', [PasswordResetController::class, 'showRequest'])->name('customer.password.forgot');
        Route::post('/password/forgot', [PasswordResetController::class, 'sendCode'])->name('customer.password.send-code');
        Route::get('/password/code', [PasswordResetController::class, 'showCode'])->name('customer.password.code');
        Route::post('/password/code', [PasswordResetController::class, 'verifyCode'])->name('customer.password.verify');
        Route::post('/password/code/resend', [PasswordResetController::class, 'resendCode'])->name('customer.password.resend');
        Route::get('/password/reset', [PasswordResetController::class, 'showReset'])->name('customer.password.reset');
        Route::post('/password/reset', [PasswordResetController::class, 'reset'])->name('customer.password.update');
    });

    Route::middleware('customer.auth')->group(function (): void {
        Route::get('/', [AccountController::class, 'index'])->name('account');
        Route::post('/logout', LogoutController::class)->name('customer.logout');

        // RV-22: «Мои отзывы».
        Route::middleware(EnsureReviewsEnabled::class)->prefix('reviews')->group(function (): void {
            Route::get('/', [ReviewsController::class, 'index'])->name('customer.reviews');
            Route::post('/reminders', [ReviewsController::class, 'reminders'])->name('customer.reviews.reminders');
            Route::post('/{review}', [ReviewsController::class, 'update'])->whereNumber('review')->name('customer.reviews.update');
            Route::post('/{review}/delete', [ReviewsController::class, 'destroy'])->whereNumber('review')->name('customer.reviews.destroy');
        });

        Route::get('/profile', [ProfileController::class, 'show'])->name('customer.profile');
        Route::post('/profile', [ProfileController::class, 'update'])->name('customer.profile.update');
        Route::post('/profile/telegram-phone', [ProfileController::class, 'saveTelegramPhone'])->name('customer.profile.telegram-phone');
        Route::get('/phone', [PhoneVerificationController::class, 'show'])->name('customer.phone');
        Route::post('/profile/password', [ProfileController::class, 'updatePassword'])->name('customer.profile.password');
        Route::post('/profile/email', [ProfileController::class, 'requestEmail'])->name('customer.email.request');
        Route::get('/profile/email/confirm', [ProfileController::class, 'showEmailConfirm'])->name('customer.email.confirm');
        Route::post('/profile/email/confirm', [ProfileController::class, 'confirmEmail'])->name('customer.email.confirm.store');
        Route::post('/profile/email/confirm/resend', [ProfileController::class, 'resendEmailCode'])->name('customer.email.confirm.resend');

        // CA-09: address book.
        Route::get('/addresses', [AddressController::class, 'index'])->name('customer.addresses');
        Route::post('/addresses', [AddressController::class, 'store'])->name('customer.addresses.store');
        Route::post('/addresses/{address}', [AddressController::class, 'update'])->whereNumber('address')->name('customer.addresses.update');
        Route::post('/addresses/{address}/default', [AddressController::class, 'makeDefault'])->whereNumber('address')->name('customer.addresses.default');
        Route::post('/addresses/{address}/delete', [AddressController::class, 'destroy'])->whereNumber('address')->name('customer.addresses.destroy');

        // GC-35: certificates bound to the customer.
        Route::get('/certificates', CertificatesController::class)->name('customer.certificates');

        // LP-28: the points of the customer.
        Route::get('/bonuses', [BonusesController::class, 'show'])->name('customer.bonuses');
        Route::post('/bonuses/notices', [BonusesController::class, 'notices'])->name('customer.bonuses.notices');

        // CR-07: «Отсрочка платежа», only while it is on.
        Route::get('/credit', CreditController::class)->middleware(EnsureCredit::class)->name('customer.credit');

        // CA-10: company requisites.
        Route::get('/company', [CompanyController::class, 'show'])->name('customer.company');
        Route::post('/company', [CompanyController::class, 'save'])->name('customer.company.save');
        Route::post('/company/delete', [CompanyController::class, 'destroy'])->name('customer.company.destroy');

        // CO-03…CO-05: several companies and members, only while switched on.
        Route::middleware(EnsureCompanies::class)->group(function (): void {
            Route::post('/buying-as', BuyingAsController::class)->name('customer.buying-as');
            Route::post('/companies', [CompaniesController::class, 'store'])->name('customer.companies.store');
            Route::prefix('companies/{company}')->whereNumber(['company', 'member'])->group(function (): void {
                Route::get('/', [CompaniesController::class, 'show'])->name('customer.companies.show');
                Route::post('/', [CompaniesController::class, 'update'])->name('customer.companies.update');
                Route::post('/archive', [CompaniesController::class, 'archive'])->name('customer.companies.archive');
                Route::post('/delete', [CompaniesController::class, 'destroy'])->name('customer.companies.destroy');
                Route::post('/invite', [CompaniesController::class, 'invite'])->middleware('throttle:20,1')->name('customer.companies.invite');
                Route::post('/notify', [CompaniesController::class, 'notify'])->name('customer.companies.notify');
                Route::post('/leave', [CompaniesController::class, 'leave'])->name('customer.companies.leave');
                Route::post('/members/{member}', [CompaniesController::class, 'member'])->name('customer.companies.member');
                Route::post('/members/{member}/remove', [CompaniesController::class, 'remove'])->name('customer.companies.remove');
                Route::post('/members/{member}/transfer', [CompaniesController::class, 'transfer'])->name('customer.companies.transfer');
            });
        });

        // CA-11, CA-13, CA-28: order history, detail by UUID, repeat order.
        Route::get('/orders', [OrderHistoryController::class, 'index'])->name('customer.orders');
        // TC-04: the target of the «повторите заказ» link (one system link serves every customer).
        Route::get('/repeat-order', [OrderHistoryController::class, 'latest'])->name('customer.orders.latest');
        Route::get('/orders/{uuid}', [OrderHistoryController::class, 'show'])->name('customer.orders.show');
        Route::post('/orders/{uuid}/repeat', [OrderHistoryController::class, 'repeat'])->name('customer.orders.repeat');
        // CX-10: the order blank / invoice as PDF (groups with the allow_order_blank flag).
        Route::get('/orders/{uuid}/blank', OrderBlankController::class)->name('customer.orders.blank');

        // CX-01, CX-04…CX-09: order history exports, the list «Мои выгрузки», the download by UUID.
        Route::get('/exports', [ExportController::class, 'index'])->name('customer.exports');
        Route::post('/exports', [ExportController::class, 'store'])->name('customer.exports.store');
        Route::get('/exports/{uuid}', [ExportController::class, 'download'])->name('customer.exports.download');

        // CA-18: cabinet notifications.
        Route::get('/notifications', [NotificationController::class, 'index'])->name('customer.notifications');
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('customer.notifications.read-all');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->whereNumber('notification')->name('customer.notifications.read');

        // SB-06: the advertising consent, per channel.
        Route::post('/notifications/marketing', MarketingPreferenceController::class)->name('customer.marketing.update');

        // TG-07: connect / disconnect the customer's Telegram (the bot asks for confirmation).
        Route::post('/notifications/telegram', [TelegramLinkController::class, 'connect'])->middleware('throttle:10,1')->name('customer.telegram.connect');
        Route::post('/notifications/telegram/disconnect', [TelegramLinkController::class, 'disconnect'])->name('customer.telegram.disconnect');
        Route::post('/notifications/telegram/events', [TelegramLinkController::class, 'events'])->name('customer.telegram.events');

        // BS-09: «Жду поступления».
        Route::post('/notifications/back-in-stock/{subscription}/cancel', CancelStockSubscriptionController::class)->whereNumber('subscription')->name('customer.back-in-stock.cancel');

        // CA-16: security section, deleting the account with a code.
        Route::get('/security', [SecurityController::class, 'show'])->name('customer.security');
        Route::post('/security/delete', [SecurityController::class, 'requestDeletion'])->name('customer.security.delete.request');
        Route::get('/security/delete', [SecurityController::class, 'showConfirm'])->name('customer.security.delete');
        Route::post('/security/delete/confirm', [SecurityController::class, 'confirmDeletion'])->name('customer.security.delete.confirm');
        Route::post('/security/delete/resend', [SecurityController::class, 'resendDeletionCode'])->name('customer.security.delete.resend');

        // CP-09: «Ваши цены по договору»; the file at most 10 times per hour.
        Route::get('/contract-prices', [ContractPricesController::class, 'show'])->name('customer.contract-prices');
        Route::get('/contract-prices/download', [ContractPricesController::class, 'download'])->middleware('throttle:10,60')->name('customer.contract-prices.download');

        // CG-17: the wholesale price list of the customer's group, 10 downloads per hour.
        Route::get('/price-list', [PriceListController::class, 'account'])->middleware('throttle:10,60')->name('customer.price-list');

        // CG-20: wholesale access application (stage 9, part B).
        Route::post('/wholesale', [WholesaleApplicationController::class, 'store'])->name('customer.wholesale.store');
    });

    // CO-07: the link of an invitation, also for a guest.
    Route::middleware([EnsureCompanies::class, 'throttle:30,1'])->prefix('company-invitations/{token}')->group(function (): void {
        Route::get('/', [CompanyInvitationController::class, 'show'])->name('customer.company.invitation');
        Route::post('/', [CompanyInvitationController::class, 'accept'])->name('customer.company.invitation.accept');
    });

    // CG-20: a guest sees an invitation to register, a signed-in customer the application form or its status.
    Route::get('/wholesale', [WholesaleApplicationController::class, 'show'])->name('customer.wholesale');
});

// CG-17: the price list of «Гость», only while that group sees the section; 10 downloads per hour.
Route::get('/price-list.xlsx', [PriceListController::class, 'guest'])->middleware('throttle:10,60')->name('price-list.guest');

// CG-18: staff look at the storefront as a customer group (a flag of the staff session, not a customer login); POST so that CSRF protects it.
Route::post('/preview-as/exit', [ViewerPreviewController::class, 'exit'])->name('viewer.preview.exit');
Route::post('/preview-as/{group}', [ViewerPreviewController::class, 'enter'])->whereNumber('group')->name('viewer.preview');

// TH-27: buttons of the staff theme preview bar (a flag of the staff session; each action re-checks the right).
Route::post('/theme-preview/step', [ThemePreviewController::class, 'step'])->name('theme.preview.step');
Route::post('/theme-preview/apply', [ThemePreviewController::class, 'apply'])->name('theme.preview.apply');
Route::post('/theme-preview/exit', [ThemePreviewController::class, 'exit'])->name('theme.preview.exit');

// «Приведи друга» (stage 34, LP-37): the personal link of a customer; the limit is in the controller.
Route::get('/r/{code}', ReferralLinkController::class)->where('code', '[A-Za-z0-9]{1,12}')->name('referral');

// Quick order (stage 36, QO-01): 404 while it is off and for a viewer without access.
Route::middleware([EnsureQuickOrder::class, 'account.private'])->prefix('quick-order')->group(function (): void {
    Route::get('/', [QuickOrderController::class, 'show'])->name('quick-order');
    Route::post('/file', [QuickOrderController::class, 'upload'])->middleware('throttle:30,1,quick-order-post')->name('quick-order.file');
    Route::get('/sample', [QuickOrderController::class, 'sample'])->middleware('throttle:30,1,quick-order-sample')->name('quick-order.sample');
});

// Sales (stage 4): cart, checkout and the "thank you" page addressed by the order UUID (SF-40…47).
Route::get('/cart', [CartController::class, 'show'])->name('cart');
Route::post('/cart/add', [CartController::class, 'add'])->middleware('throttle:60,1')->name('cart.add');
// BT-05: «Добавить оба» of the product page.
Route::post('/cart/together', [CartController::class, 'together'])->middleware('throttle:30,1,cart-together')->name('cart.together');
Route::get('/checkout', CheckoutController::class)->name('checkout');
// AH-02: address hints, only through the server of the shop; 404 while they are off.
Route::post('/address/suggest', AddressSuggestController::class)->middleware([EnsureAddressHints::class, 'throttle:address-hints'])->name('address.suggest');
// PP-08: the points of the pickup map; 404 while the map is off or was not opened.
Route::get('/checkout/pickup-points', PickupPointsController::class)->name('checkout.pickup-points');
// AN-10: the address the «Спасибо» page replaces its own with; declared before the UUID route.
Route::get('/order/thanks', [OrderThanksController::class, 'remembered'])->middleware('throttle:30,1')->name('order.thanks.session');
Route::get('/order/{uuid}', OrderThanksController::class)->middleware('throttle:30,1')->name('order.thanks');

// Promo links (stage 13, PM-21…PM-25): 302 to an internal target, attribution and promo code cookies; noindex.
Route::get('/go/{slug}', PromoLinkController::class)->where('slug', '[A-Za-z0-9-]{1,64}')->middleware('throttle:120,1')->name('promo-link');

// GC-17: the certificate balance page; 404 while certificates or the page are off.
Route::middleware(EnsureCertificatePage::class)->group(function (): void {
    Route::get('/gift-card', [GiftCardController::class, 'show'])->middleware('throttle:60,1,gift-card')->name('gift-card.show');
    Route::post('/gift-card', [GiftCardController::class, 'check'])->middleware('throttle:30,1,gift-card-check')->name('gift-card.check');
});

// Admin file endpoints (exports, import template): panel authentication, administrators and managers only.
Route::middleware([FilamentAuthenticate::class, EnsureStaffSecurity::class])
    ->prefix((string) config('shop.admin_path'))
    ->group(function (): void {
        Route::get('/exports/{export}/download', ExportDownloadController::class)->name('admin.exports.download');
        Route::get('/import/template', ImportTemplateController::class)->name('admin.import.template');
        // CK-16: the cookie banner in the current theme.
        Route::get('/cookie-banner-preview', CookieBannerPreviewController::class)->name('admin.cookie-banner.preview');
        Route::get('/imports/{import}/download/{kind}', ImportFileDownloadController::class)
            ->whereIn('kind', ['source', 'errors'])
            ->name('admin.imports.download');
        // GC-28…GC-32: the pages with certificate codes, outside Livewire.
        // GC-18: «Оплатить сертификатом» of an order (the code is typed outside Livewire).
        Route::get('/certificate-tools/orders/{order}', [CertificateOrderController::class, 'form'])->name('admin.certificates.redeem');
        Route::post('/certificate-tools/orders/{order}', [CertificateOrderController::class, 'preview'])->middleware('throttle:30,1,certificate-redeem')->name('admin.certificates.redeem.preview');
        Route::post('/certificate-tools/orders/{order}/confirm', [CertificateOrderController::class, 'confirm'])->middleware('throttle:30,1,certificate-redeem')->name('admin.certificates.redeem.confirm');
        Route::get('/certificate-tools/find', [CertificateController::class, 'findForm'])->name('admin.certificates.find-form');
        Route::post('/certificate-tools/find', [CertificateController::class, 'find'])->middleware('throttle:30,1,certificate-find')->name('admin.certificates.find');
        Route::get('/certificate-tools/{certificate}/code', [CertificateController::class, 'code'])->whereNumber('certificate')->name('admin.certificates.code');
        Route::post('/certificate-tools/{certificate}/send', [CertificateController::class, 'send'])->whereNumber('certificate')->name('admin.certificates.send');
        Route::get('/certificate-tools/{certificate}/pdf', [CertificateController::class, 'pdf'])->whereNumber('certificate')->name('admin.certificates.pdf');
        // Browser fallback of the import queue (IM-10); POST: CSRF-protected by the web middleware group.
        Route::post('/imports/{import}/process-next', ImportProcessNextController::class)->name('admin.imports.process-next');
    });

// ---------------------------------------------------------------------------------------------
// Admin: requests (stage 4, OR-06). Kept apart from the storefront routes above.
// ---------------------------------------------------------------------------------------------
Route::middleware([FilamentAuthenticate::class, EnsureStaffSecurity::class])
    ->prefix((string) config('shop.admin_path'))
    ->group(function (): void {
        Route::get('/orders/{order}/print', OrderPrintController::class)->name('admin.orders.print');
        // CX-13: the same document as the cabinet blank (invoice or blank), as a PDF file.
        Route::get('/orders/{order}/pdf', OrderPdfController::class)->name('admin.orders.pdf');
        // SH-08: the label of a shipment (`shipments.view`).
        Route::get('/shipments/{shipment}/label', ShipmentLabelController::class)->whereNumber('shipment')->name('admin.shipments.label');
        // RT-22: the statement of a return; 404 while returns are off.
        Route::get('/returns/{return}/statement', ReturnStatementController::class)
            ->whereNumber('return')
            ->middleware(RequireWarehouseFeature::class.':returns_enabled')
            ->name('admin.returns.pdf');
    });

// Stage 25 T4 (PM-31): download of a promo link QR code (`promo_links.view`, 60 requests a minute per staff member).
// No file extension in the path: shared hosting may serve `*.png` / `*.svg` as static files without reaching PHP.
Route::middleware([FilamentAuthenticate::class, EnsureStaffSecurity::class, 'throttle:60,1,promo-qr'])
    ->prefix((string) config('shop.admin_path'))
    ->group(function (): void {
        Route::get('/promo-links/{promoLink}/qr/{format}', PromoLinkQrController::class)
            ->whereNumber('promoLink')
            ->whereIn('format', ['png', 'svg'])
            ->name('admin.promo-links.qr');
    });

// AD-11: cron setup instructions linked from the scheduler warning; administrators and managers.
Route::middleware([FilamentAuthenticate::class, EnsureStaffSecurity::class])
    ->prefix((string) config('shop.admin_path'))
    ->group(function (): void {
        Route::get('/help/cron', CronHelpController::class)->name('admin.help.cron');
    });
