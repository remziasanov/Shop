<?php

declare(strict_types=1);

namespace App\Services\Reviews;

/**
 * RV-15: the average of the published ratings, one decimal, half up, computed in integers.
 */
final class ReviewRating
{
    /** Tenths of the average (43 = 4,3), or null when there is nothing to average. */
    public static function tenths(int $sum, int $count): ?int
    {
        return $count > 0 ? intdiv($sum * 20 + $count, 2 * $count) : null;
    }

    /** «4,3» for people. */
    public static function format(int $sum, int $count): ?string
    {
        $tenths = self::tenths($sum, $count);

        return $tenths === null ? null : intdiv($tenths, 10).','.($tenths % 10);
    }

    /** «4.3» for structured data. */
    public static function decimal(int $sum, int $count): ?string
    {
        $tenths = self::tenths($sum, $count);

        return $tenths === null ? null : intdiv($tenths, 10).'.'.($tenths % 10);
    }
}
