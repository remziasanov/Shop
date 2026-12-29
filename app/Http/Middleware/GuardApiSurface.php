<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Integrations\Api\ApiFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API-01: runs before routing. With the API off every `api/*` request, whatever its method or token, gets the very 404 an
 * unknown address gets (no query, no difference). With the API on its answers are never cached.
 */
class GuardApiSurface
{
    public function __construct(private readonly ApiFeatures $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*')) {
            return $next($request);
        }

        if (! $this->features->enabled()) {
            // The message of the router.
            throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
