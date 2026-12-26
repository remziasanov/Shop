<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use InvalidArgumentException;

/**
 * LP-14: splits the points discount between the lines in proportion to what is left of each, leaving at least one
 * rouble in every line. No database.
 */
final class PointsAllocator
{
    private const FLOOR = 100;

    /**
     * @param  array<int|string, int>  $rests
     */
    public static function capacity(array $rests): int
    {
        return array_sum(array_map(fn (int $rest): int => max(0, $rest - self::FLOOR), $rests));
    }

    /**
     * @param  array<int|string, int>  $rests  kopecks by line, in the order of the line ids
     * @return array<int|string, int> the share of every line, summing to `$discount`
     */
    public function allocate(array $rests, int $discount): array
    {
        $shares = array_map(fn (): int => 0, $rests);

        if ($discount <= 0) {
            return $shares;
        }

        if ($discount > self::capacity($rests)) {
            throw new InvalidArgumentException('The points discount does not fit the lines (LP-14).');
        }

        $sum = array_sum(array_map(fn (int $rest): int => max(0, $rest), $rests));
        $given = 0;

        foreach ($rests as $key => $rest) {
            $share = $rest <= 0 ? 0 : (int) bcdiv(bcmul((string) $discount, (string) $rest), (string) $sum, 0);
            $shares[$key] = $share;
            $given += $share;
        }

        // The remainder of the division goes to the line with the largest rest (the first one of equals).
        $largest = array_keys($rests, max($rests), true)[0];
        $shares[$largest] += $discount - $given;

        $excess = 0;

        foreach ($rests as $key => $rest) {
            $cap = max(0, $rest - self::FLOOR);

            if ($shares[$key] > $cap) {
                $excess += $shares[$key] - $cap;
                $shares[$key] = $cap;
            }
        }

        while ($excess > 0) {
            $free = [];

            foreach ($rests as $key => $rest) {
                $free[$key] = max(0, $rest - self::FLOOR) - $shares[$key];
            }

            $key = array_keys($free, max($free), true)[0];
            $take = min($excess, $free[$key]);
            $shares[$key] += $take;
            $excess -= $take;
        }

        return $shares;
    }
}
