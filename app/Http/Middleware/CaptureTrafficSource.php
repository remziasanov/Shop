<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Promo\BotDetector;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AN-13, AN-15: remembers the traffic source of a storefront page view. Only successful HTML pages asked by GET count:
 * not the admin panel, Livewire, JSON, `/go/` (it redirects to the labelled address), the Mini App entry, files or robots.
 */
class CaptureTrafficSource
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->isPageView($request, $response)) {
            return $response;
        }

        $resolver = app(TrafficSourceResolver::class);

        if ($resolver->enabled() && ($cookie = $resolver->remember($request)) !== null) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    private function isPageView(Request $request, Response $response): bool
    {
        if (! $request->isMethod('GET') || ! $request->hasSession() || $request->ajax() || $request->expectsJson() || $request->hasHeader('X-Livewire')) {
            return false;
        }

        if (! $response->isSuccessful() || ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            return false;
        }

        $admin = trim((string) config('shop.admin_path'), '/');

        if ($request->is('go/*', 'tg', 'tg/*', 'livewire*', 'livewire-*/*') || ($admin !== '' && $request->is($admin, $admin.'/*'))) {
            return false;
        }

        return ! BotDetector::isBot($request->userAgent());
    }
}
