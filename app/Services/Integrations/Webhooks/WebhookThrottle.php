<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Support\AtomicRateLimiter;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * WH-09: 60 sendings a minute per address, and at most 20 seconds of queue time a minute for the sending of all
 * addresses, so that mail, imports and notices never wait for a slow receiver. Both counters live in the file cache.
 */
final class WebhookThrottle
{
    public const PER_MINUTE = 60;

    public const BUDGET_MS = 20_000;

    /** A check of the address and a sending may take this long, so one starts only while both still fit the budget. */
    private const RESERVE_MS = (WebhookSender::CHECK_TIMEOUT + WebhookSender::TIMEOUT) * 1000;

    public function allowsSending(): bool
    {
        return $this->spentMs() + self::RESERVE_MS <= self::BUDGET_MS;
    }

    public function spentMs(): int
    {
        return (int) Cache::get($this->budgetKey(), 0);
    }

    public function spend(CarbonInterface $startedAt, int $milliseconds): void
    {
        $key = $this->budgetKey($startedAt);
        Cache::add($key, 0, 180);
        Cache::increment($key, $milliseconds);
    }

    /** Counts a sending of the address; false once the minute is full. */
    public function hit(int $endpointId): bool
    {
        return AtomicRateLimiter::hit('webhook:'.$endpointId, 60) <= self::PER_MINUTE;
    }

    /**
     * When a postponed message should be tried again: the next minute, spread further out the more messages were already
     * put off in this one.
     */
    public function nextSlot(): CarbonInterface
    {
        $key = 'webhooks:deferred:'.now()->format('YmdHi');
        Cache::add($key, 0, 180);
        $deferred = (int) Cache::increment($key);

        return now()->startOfMinute()->addMinutes(1 + intdiv(max($deferred - 1, 0), self::PER_MINUTE));
    }

    private function budgetKey(?CarbonInterface $at = null): string
    {
        return 'webhooks:budget:'.($at ?? now())->format('YmdHi');
    }
}
