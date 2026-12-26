<?php

declare(strict_types=1);

namespace App\Services\Promo;

use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;

/**
 * Brute-force protection of the promo code input (PM-14): at most 10 attempts a minute and 50 an hour per IP address
 * and per session, and a 30 second pause after 5 failed attempts in a row. Everything lives in the cache store
 * (`file` on the hosting), so no table is needed; the failure counter and the pause are kept per IP and per session too.
 *
 * Gift certificate codes use the same guard with a scope of their own (GC-11, D-343): separate counters and stricter
 * limits, see {@see AttemptScope}. Without a scope the guard works on promo codes exactly as before.
 *
 * The IP subject is {@see ClientIpKey} (an IPv6 host by its /64 network) and attempts are counted first and compared
 * after, atomically (RE-02, D-209). Use: {@see attempt()} before evaluating a code (a positive number means «too many
 * attempts», do not evaluate), then {@see failed()} or {@see succeeded()} with the outcome.
 */
final class PromoAttemptGuard
{
    public const PER_MINUTE = 10;

    public const PER_HOUR = 50;

    public const FAILURES_BEFORE_PAUSE = 5;

    public const PAUSE_SECONDS = 30;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly Repository $cache,
    ) {}

    /**
     * Counts the attempt first and then decides: seconds the visitor has to wait (0 = the attempt is allowed, it is
     * counted). A refused attempt keeps its hit.
     */
    public function attempt(string $ip, string $sessionId, ?AttemptScope $scope = null): int
    {
        $scope ??= AttemptScope::promo();
        $wait = 0;

        foreach ($this->subjects($ip, $sessionId, $scope) as $subject) {
            $until = $this->cache->get($this->key($scope, 'pause', $subject));

            if (is_int($until)) {
                $wait = max($wait, $until - Carbon::now()->getTimestamp());
            }

            foreach ([['minute', $scope->perMinute, 60], ['hour', $scope->perHour, 3600]] as [$kind, $max, $decay]) {
                if ($max === null) {
                    continue;
                }

                $key = $this->key($scope, $kind, $subject);

                if (AtomicRateLimiter::hit($key, $decay) > $max) {
                    $wait = max($wait, $this->limiter->availableIn($key), 1);
                }
            }
        }

        return max(0, $wait);
    }

    /**
     * A refused code: the fifth (certificates: third) failure in a row starts the pause.
     */
    public function failed(string $ip, string $sessionId, ?AttemptScope $scope = null): void
    {
        $scope ??= AttemptScope::promo();

        if ($scope->countsSiteWide) {
            $this->countSiteFailure($scope);
        }

        if ($scope->failuresBeforePause === null) {
            return;
        }

        foreach ($this->subjects($ip, $sessionId, $scope) as $subject) {
            $key = $this->key($scope, 'fails', $subject);
            $this->cache->add($key, 0, 3600);
            $count = (int) $this->cache->increment($key);

            if ($count >= $scope->failuresBeforePause) {
                $this->cache->put($this->key($scope, 'pause', $subject), Carbon::now()->getTimestamp() + $scope->pauseSeconds, $scope->pauseSeconds);
            }
        }
    }

    /**
     * An accepted code ends the series of failures.
     */
    public function succeeded(string $ip, string $sessionId, ?AttemptScope $scope = null): void
    {
        $scope ??= AttemptScope::promo();

        foreach ($this->subjects($ip, $sessionId, $scope) as $subject) {
            $this->cache->forget($this->key($scope, 'fails', $subject));
        }
    }

    /**
     * Failed attempts of the scope over the whole site in the busiest of the current and the previous hour (GC-11).
     */
    public function siteFailures(?AttemptScope $scope = null): int
    {
        $scope ??= AttemptScope::certificate();
        $hour = intdiv(Carbon::now()->getTimestamp(), 3600);

        return max(
            (int) $this->cache->get($scope->prefix.':site:'.$hour, 0),
            (int) $this->cache->get($scope->prefix.':site:'.($hour - 1), 0),
        );
    }

    /**
     * «Слишком много попыток. Повторите через N с.»
     */
    public function message(int $seconds, ?AttemptScope $scope = null): string
    {
        return __(($scope ?? AttemptScope::promo())->messageKey, ['seconds' => max(1, $seconds)]);
    }

    private function countSiteFailure(AttemptScope $scope): void
    {
        $key = $scope->prefix.':site:'.intdiv(Carbon::now()->getTimestamp(), 3600);
        $this->cache->add($key, 0, 7200);
        $this->cache->increment($key);
    }

    /**
     * @return list<string>
     */
    private function subjects(string $ip, string $sessionId, AttemptScope $scope): array
    {
        $session = 'session:'.sha1($sessionId);

        return $scope->sessionOnly ? [$session] : ['ip:'.sha1(ClientIpKey::of($ip)), $session];
    }

    private function key(AttemptScope $scope, string $kind, string $subject): string
    {
        return $scope->prefix.':'.$kind.':'.$subject;
    }
}
