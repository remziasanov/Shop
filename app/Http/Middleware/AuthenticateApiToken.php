<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Integrations\Api\ApiAuthenticator;
use App\Services\Integrations\Api\ApiException;
use App\Services\Integrations\Api\ApiJournal;
use App\Services\Integrations\Api\ApiResponses;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API-03: the token check of an API route (the parameter is the ability, or `any`), the rate limit headers and the
 * request journal (API-12). No session, no signed-in user.
 */
class AuthenticateApiToken
{
    public function __construct(private readonly ApiAuthenticator $authenticator, private readonly ApiJournal $journal) {}

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $started = hrtime(true);

        try {
            $this->authenticator->authenticate($request, $ability);
            $response = $next($request);
        } catch (ApiException $e) {
            $response = ApiResponses::error($e->getStatusCode(), $e->errorCode, $e->getHeaders(), $e->fields);
        }

        $rate = $request->attributes->get('api_rate');

        if (is_array($rate)) {
            $response->headers->set('X-RateLimit-Limit', (string) $rate['limit']);
            $response->headers->set('X-RateLimit-Remaining', (string) $rate['remaining']);
        }

        $this->journal->record($request, $response, $started);

        return $response;
    }
}
