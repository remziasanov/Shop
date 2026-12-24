<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Rounding of discounts in integer kopecks (PM-08, DS-10): percent half-up per base, a fixed amount split by the largest
 * remainder method. Shared by the promo codes and the automatic discounts, so they can never round differently.
 */
final class DiscountMath
{
    /**
     * `$hundredths` is the percent × 100 (10.50 % = 1050); the result is rounded half-up to the kopeck.
     */
    public static function percentOf(int $base, int $hundredths): int
    {
        $hundredths = max(0, min(10000, $hundredths));

        return (int) bcdiv(bcadd(bcmul((string) $base, (string) $hundredths), '5000'), '10000', 0);
    }

    /**
     * Percent of every base, each rounded on its own.
     *
     * @param  list<int>  $bases
     * @return list<int>
     */
    public static function percentShares(array $bases, int $hundredths): array
    {
        return array_map(fn (int $base): int => self::percentOf($base, $hundredths), $bases);
    }

    /**
     * A fixed amount (at most the sum of the bases) split in proportion to the bases by the largest remainder method,
     * so that the shares add up to exactly the amount; ties go to the earlier row.
     *
     * @param  list<int>  $bases
     * @return list<int>
     */
    public static function fixedShares(array $bases, int $amount): array
    {
        $sum = array_sum($bases);
        $amount = max(0, min($amount, $sum));

        if ($sum === 0 || $amount === 0) {
            return array_fill(0, count($bases), 0);
        }

        $shares = [];
        $remainders = [];
        $given = 0;

        foreach ($bases as $i => $base) {
            $product = bcmul((string) $amount, (string) $base);
            $shares[$i] = (int) bcdiv($product, (string) $sum, 0);
            $remainders[$i] = (int) bcmod($product, (string) $sum);
            $given += $shares[$i];
        }

        $order = array_keys($bases);
        usort($order, fn (int $a, int $b): int => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);

        for ($left = $amount - $given, $k = 0; $left > 0; $left--, $k++) {
            $shares[$order[$k]]++;
        }

        return $shares;
    }
}
