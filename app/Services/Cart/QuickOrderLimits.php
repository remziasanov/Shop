<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Services\Access\ViewerContext;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * QO-06: parses and files per customer (a guest: per address).
 */
final class QuickOrderLimits
{
    public const PARSES_PER_MINUTE = 10;

    public const FILES_PER_HOUR = 5;

    /** The suggestions of the row form, as the header search (60 a minute). */
    public const SUGGESTIONS_PER_MINUTE = 60;

    public function __construct(private readonly ViewerContext $viewer) {}

    /** Answers with the 429 page when the limit is used up. */
    public function parse(Request $request): void
    {
        $this->assert('quick-order-parse:'.$this->owner($request), self::PARSES_PER_MINUTE, 60);
    }

    public function file(Request $request): void
    {
        $this->assert('quick-order-file:'.$this->owner($request), self::FILES_PER_HOUR, 3600);
    }

    public function allowsSuggestion(Request $request): bool
    {
        return AtomicRateLimiter::hit('quick-order-suggest:'.$this->owner($request), 60) <= self::SUGGESTIONS_PER_MINUTE;
    }

    private function assert(string $key, int $limit, int $seconds): void
    {
        if (AtomicRateLimiter::hit($key, $seconds) > $limit) {
            abort(429, __('b2b.quick.errors.throttled'), ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
    }

    private function owner(Request $request): string
    {
        $customer = $this->viewer->customer();

        return $customer !== null ? 'customer:'.$customer->id : 'ip:'.ClientIpKey::of($request->ip());
    }
}
