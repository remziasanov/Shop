<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateCustomer;
use App\Http\Middleware\CanonicalHost;
use App\Http\Middleware\CaptureTrafficSource;
use App\Http\Middleware\GuardApiSurface;
use App\Http\Middleware\PrivateAccountPage;
use App\Http\Middleware\RedirectIfCustomer;
use App\Http\Middleware\ResolveViewer;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StorefrontOpen;
use App\Http\Middleware\TelegramCookieMode;
use App\Http\Middleware\ThemePreviewHeaders;
use App\Http\Middleware\ThrottleByClientNetwork;
use App\Http\Middleware\ValidateCustomerSession;
use App\Services\Blog\BlogRedirects;
use App\Services\Catalog\RedirectService;
use App\Services\Integrations\Api\ApiResponses;
use App\Services\Notifications\MailDeliveryException;
use App\Support\SanitizedQueryException;
use App\Support\TrustedHosts;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // API-01: outside the `web` group (no session, cookies or CSRF).
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // TM-03: behind the nginx of Beget ONLY X-Forwarded-Proto counts (for isSecure()). X-Forwarded-For/Host are never
        // trusted, so the client IP cannot be spoofed even with TRUSTED_PROXIES=* (the proxies come from TRUSTED_PROXIES,
        // config/trustedproxy.php; none by default).
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_PROTO);
        $middleware->append(SecurityHeaders::class);
        // API-01: with the API off every api/* address answers like an unknown one.
        $middleware->append(GuardApiSurface::class);
        // API-01: no CORS headers: the API is not called from other sites, and nothing else needs them.
        $middleware->remove(HandleCors::class);
        // SF-08: the consent cookie is set by JavaScript, so it is not encrypted. AG-06: the age cookie is read by
        // CSS and a tiny script without a server round trip, so it is plain too. WL-03: the guest favorites cookie is read
        // by the script that marks the heart buttons (D-220).
        $middleware->encryptCookies(except: ['cookie_consent', 'shop_age', 'shop_wl']);
        // D-057: only the host of APP_URL (and its www. alias) is accepted. TrustHosts itself is inactive in the
        // local environment and in unit tests; the list is resolved per request, so a cached config works.
        $middleware->trustHosts(at: fn (): array => TrustedHosts::patterns(), subdomains: false);
        // D-057: the www./bare twin of the APP_URL host is redirected to the canonical host (production only).
        $middleware->prepend(CanonicalHost::class);
        // SF-05: closed mode for the storefront; CG-16: the viewer's customer group (stage 8: always the guest).
        // TM-03: the session and XSRF cookies of the Mini App get SameSite=None; Secure; Partitioned (right after StartSession).
        $middleware->web(append: [TelegramCookieMode::class, StorefrontOpen::class, ResolveViewer::class, ThemePreviewHeaders::class]);
        // CA-31, CA-32: a customer session with an outdated auth_version ends; the staff session is not touched.
        $middleware->web(append: [ValidateCustomerSession::class]);
        // AN-13: the traffic source of a storefront page view.
        $middleware->web(append: [CaptureTrafficSource::class]);
        $middleware->alias([
            'customer.auth' => AuthenticateCustomer::class,
            'customer.guest' => RedirectIfCustomer::class,
            'account.private' => PrivateAccountPage::class,
            // D-208: numeric route limits count an IPv6 visitor by /64.
            'throttle' => ThrottleByClientNetwork::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // GC-03, NF-167: typed certificate, recovery and confirmation codes are never flashed into the session.
        $exceptions->dontFlash(['certificate_code', 'recoveryCode', 'confirmation_code']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // NF-15, D-206: reported, logged and rendered query exceptions carry no bound values (and no driver text that
        // may echo a value). With APP_DEBUG on (a developer machine, demo data) the full message stays for debugging.
        $exceptions->map(fn (QueryException $e) => config('app.debug') ? $e : SanitizedQueryException::from($e));

        // This catch-all mapper MUST stay the LAST map(): Laravel uses the first matching mapper in registration order,
        // so any map() added after it would never run.
        // D-206: an exception that wraps a QueryException (a ViewException repeats the query text with values) is reported
        // without the values as well; HTTP exceptions keep their class and status.
        // NF-15, D-226: a mail error is reported without the addresses, in any mode. In the console (the queue worker
        // of cron) with APP_DEBUG off any other error loses them too; web responses depend on the exception class, so
        // there only mail errors are replaced. failed_jobs does not pass through here: see SanitizingFailedJobProvider.
        $exceptions->map(fn (Throwable $e) => $e instanceof HttpExceptionInterface || $e instanceof ValidationException
            ? $e
            : MailDeliveryException::sanitize(
                config('app.debug') ? $e : SanitizedQueryException::sanitize($e),
                anyAddress: ! config('app.debug') && app()->runningInConsole(),
            ));

        // API-11: the one error format of the API, only while it is on.
        $exceptions->render(fn (Throwable $e, Request $request) => ApiResponses::render($e, $request));

        // SF-80, D-018: a storefront 404 (unknown route or ModelNotFoundException, which Laravel converts
        // to NotFoundHttpException) is checked against the slug-change redirects; only then is a query made.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
                return null;
            }

            $adminPath = trim((string) config('shop.admin_path'), '/');

            if ($request->is('api/*', 'livewire*', 'livewire-*/*') || ($adminPath !== '' && $request->is($adminPath, $adminPath.'/*'))) {
                return null;
            }

            $path = '/'.trim($request->path(), '/');
            $target = app(RedirectService::class)->find($path);

            if ($target === null || $target === $path || ! RedirectService::isSafeTarget($target)) {
                return null;
            }

            // BL-01, NF-101: a blog redirect is served only while the blog is on and leads to a page the viewer may open.
            if (str_starts_with($path, '/blog/') && ! app(BlogRedirects::class)->allows($target)) {
                return null;
            }

            // Raw query string: Request::getQueryString() would re-sort the parameters.
            $query = $request->server->get('QUERY_STRING');

            return new RedirectResponse($target.(is_string($query) && $query !== '' ? '?'.$query : ''), 301);
        });
    })->create();
