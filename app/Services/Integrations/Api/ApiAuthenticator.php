<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\ApiAbility;
use App\Models\ApiToken;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * API-03: the check of a request, in this order: a blocked address (429, no query), a token in the address (400), a bad
 * token, expired, revoked or from a foreign address (one and the same 401), a missing ability (403), the rate limit
 * (429). The «API off» step comes before, in the surface middleware. A token is not a staff user: nothing is signed in.
 *
 * Request attributes left for the middleware: `api_token`, `api_rate` (limit and remaining) and `api_blocked`.
 */
final class ApiAuthenticator
{
    /** Failed checks per minute and address before the block. */
    public const FAILURES_PER_MINUTE = 10;

    public const BLOCK_SECONDS = 300;

    public const MAX_BODY_BYTES = 262144;

    /** Route parameter of a route that any valid token may call. */
    public const ANY = 'any';

    public function __construct(private readonly ApiRateLimit $limits) {}

    public function authenticate(Request $request, string $ability): ApiToken
    {
        $address = ClientIpKey::of($request->ip());
        $this->refuseBlocked($request, $address);

        // A token in the address ends up in web server logs, so it is refused whatever its value.
        if ($request->query->has('token') || $request->query->has('api_key')) {
            $this->failed($address);

            throw new ApiException(400, 'token_in_url');
        }

        $token = $this->tokenOf((string) $request->headers->get('Authorization', ''), $request->ip());

        if ($token === null) {
            $this->failed($address);

            throw new ApiException(401, 'unauthorized', ['WWW-Authenticate' => 'Bearer']);
        }

        $request->attributes->set('api_token', $token);

        if ($ability !== self::ANY && ! in_array(ApiAbility::from($ability)->value, $token->abilities, true)) {
            throw new ApiException(403, 'forbidden');
        }

        $rate = $this->limits->hit($token->id, ! $request->isMethodSafe());
        $request->attributes->set('api_rate', ['limit' => $rate['limit'], 'remaining' => $rate['remaining']]);

        if ($rate['retry_after'] !== null) {
            throw new ApiException(429, 'rate_limited', ['Retry-After' => (string) $rate['retry_after']]);
        }

        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY_BYTES || strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            throw new ApiException(413, 'payload_too_large');
        }

        $this->touch($token);

        return $token;
    }

    private function refuseBlocked(Request $request, string $address): void
    {
        $until = Cache::get($this->blockKey($address));

        if (is_int($until) && $until > now()->getTimestamp()) {
            $request->attributes->set('api_blocked', true);

            throw new ApiException(429, 'too_many_requests', ['Retry-After' => (string) ($until - now()->getTimestamp())]);
        }
    }

    private function failed(string $address): void
    {
        if (AtomicRateLimiter::hit('api-fail:'.$address, 60) >= self::FAILURES_PER_MINUTE) {
            Cache::put($this->blockKey($address), now()->getTimestamp() + self::BLOCK_SECONDS, self::BLOCK_SECONDS);
            RateLimiter::clear('api-fail:'.$address);
        }
    }

    private function blockKey(string $address): string
    {
        return 'api-block:'.sha1($address);
    }

    /** One query; a header that cannot be a token needs none. */
    private function tokenOf(#[SensitiveParameter] string $header, ?string $ip): ?ApiToken
    {
        if (preg_match('/\ABearer +(shp_[A-Za-z0-9]{40})\z/i', $header, $match) !== 1) {
            return null;
        }

        $hash = hash('sha256', $match[1]);
        $token = ApiToken::query()->where('token_hash', $hash)->first();

        if ($token === null || ! hash_equals($token->token_hash, $hash) || $token->revoked_at !== null
            || ($token->expires_at !== null && $token->expires_at->lessThanOrEqualTo(now()))) {
            return null;
        }

        $allowed = $token->allowed_ips ?? [];

        if ($allowed !== [] && ! IpUtils::checkIp($this->normalizedIp((string) $ip), $allowed)) {
            return null;
        }

        return $token;
    }

    /** An IPv4 client behind an IPv6 socket (::ffff:a.b.c.d) is that IPv4 address. */
    private function normalizedIp(string $ip): string
    {
        return preg_match('/\A::ffff:(\d+\.\d+\.\d+\.\d+)\z/i', $ip, $match) === 1 ? $match[1] : $ip;
    }

    /** `last_used_at` is written at most once a minute per token. */
    private function touch(ApiToken $token): void
    {
        if ($token->last_used_at !== null && $token->last_used_at->greaterThan(now()->subMinute())) {
            return;
        }

        ApiToken::query()->whereKey($token->id)->toBase()->update(['last_used_at' => now()]);
    }
}
