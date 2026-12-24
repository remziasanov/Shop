<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Exceptions\ReviewException;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use App\Support\TelegramMode;

/**
 * RV-08: five submits of a review form (a new review, an edit, a code page) a minute from an address and, in the Mini
 * App, from a Telegram account.
 */
final class ReviewSubmitLimit
{
    public const PER_MINUTE = 5;

    /**
     * @throws ReviewException 429
     */
    public static function hit(?string $ip): void
    {
        $keys = ['review-submit:'.ClientIpKey::of($ip)];

        if (($telegram = TelegramMode::telegramUserId()) !== null) {
            $keys[] = 'review-submit:tg:'.$telegram;
        }

        $refused = false;

        foreach ($keys as $key) {
            $refused = AtomicRateLimiter::hit($key, 60) > self::PER_MINUTE || $refused;
        }

        if ($refused) {
            throw new ReviewException(__('reviews.errors.throttled'), 429);
        }
    }
}
