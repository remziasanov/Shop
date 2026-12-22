<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Outgoing message limits (TG-10): 25 messages per second in total, 1 per second to one chat and 20 per minute to the
 * work chat. {@see self::acquire()} either takes a slot in every applicable bucket or none.
 *
 * Each bucket is a sliding window: the cache holds the send times (Unix milliseconds) still inside it. A counter with
 * an expiry is not enough here: the file cache of the hosting keeps expiry in whole seconds, so a «one second» window
 * would end at the next whole second. The cache TTL is one second longer than the window and is garbage collection
 * only; which entries count is decided by their times. All buckets are read and written under one cache lock, so the
 * queue workers cannot take the same slot twice; if the lock is not free in time, nothing is sent (fail closed).
 *
 * Usage note for tests: `Lock::block()` measures its timeout with the clock. A test that freezes time while the lock
 * is held by someone else would wait forever and must pass `$waitSeconds = 0`.
 */
class TelegramRateLimiter
{
    public const GLOBAL_PER_SECOND = 25;

    public const CHAT_PER_SECOND = 1;

    public const WORK_CHAT_PER_MINUTE = 20;

    public const LOCK_KEY = 'telegram:rate-limit';

    /** How long the lock may be held (a safety net if a process dies while holding it). */
    public const LOCK_SECONDS = 5;

    /** How long a sender waits for the lock before it is refused. */
    public const WAIT_SECONDS = 3;

    public function __construct(private readonly int $waitSeconds = self::WAIT_SECONDS) {}

    /**
     * @return int 0 when the message may be sent now (the slots are taken), else the seconds to wait
     */
    public function acquire(string $chatId, bool $workChat = false): int
    {
        if (! config('shop.telegram_rate_limits')) {
            return 0;
        }

        // Key, limit and window in seconds.
        $buckets = [
            ['telegram:sent:global', self::GLOBAL_PER_SECOND, 1],
            ['telegram:sent:chat:'.md5($chatId), self::CHAT_PER_SECOND, 1],
        ];

        if ($workChat) {
            $buckets[] = ['telegram:sent:work-chat', self::WORK_CHAT_PER_MINUTE, 60];
        }

        try {
            $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

            // The work under the lock takes about a millisecond: retry every 20 ms instead of the default 250 ms.
            if ($lock instanceof Lock) {
                $lock->betweenBlockedAttemptsSleepFor(20);
            }

            return $lock->block($this->waitSeconds, fn (): int => $this->take($buckets));
        } catch (LockTimeoutException) {
            return 1;
        }
    }

    /**
     * Must run under the lock.
     *
     * @param  list<array{string, int, int}>  $buckets
     */
    private function take(array $buckets): int
    {
        $now = (int) Carbon::now()->getPreciseTimestamp(3);
        $wait = 0;
        $sent = [];

        foreach ($buckets as [$key, $max, $seconds]) {
            $window = $seconds * 1000;
            // The upper bound drops times left «in the future» by a clock that was set back; anything that is not a
            // time (a damaged entry) is ignored rather than failing the send.
            $times = array_values(array_filter(
                (array) Cache::get($key, []),
                static fn (mixed $time): bool => is_int($time) && $time > $now - $window && $time <= $now + $window,
            ));

            if (count($times) >= $max) {
                $wait = max($wait, max(1, (int) ceil((min($times) + $window - $now) / 1000)));
            }

            $sent[$key] = $times;
        }

        if ($wait > 0) {
            return $wait;
        }

        foreach ($buckets as [$key, , $seconds]) {
            Cache::put($key, [...$sent[$key], $now], $seconds + 1);
        }

        return 0;
    }
}
