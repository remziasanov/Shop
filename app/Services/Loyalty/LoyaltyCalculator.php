<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

/**
 * The arithmetic of points (LP-03, LP-05, LP-06, LP-12). No database. Money is integer kopecks, points are whole
 * numbers, percents and multipliers are hundredths; products go through bcmath.
 */
final class LoyaltyCalculator
{
    /** One point is one rouble (LP-03). */
    public const POINT_KOPECKS = 100;

    /** A decimal setting or column («5.00», «1,5») in hundredths. */
    public static function hundredths(string $value): int
    {
        return (int) bcmul(str_replace(',', '.', trim($value) === '' ? '0' : trim($value)), '100', 0);
    }

    /** LP-06: floor(base × percent × multiplier / 100 000 000). */
    public static function accrual(int $base, int $percent, int $multiplier): int
    {
        if ($base <= 0 || $percent <= 0 || $multiplier <= 0) {
            return 0;
        }

        return (int) bcdiv(bcmul(bcmul((string) $base, (string) $percent), (string) $multiplier), '100000000', 0);
    }

    /** LP-05: the goods less the part paid with a certificate, rounded down to a kopeck. */
    public static function certificateBase(int $goods, int $total, int $certificate): int
    {
        if ($total <= 0) {
            return 0;
        }

        return (int) bcdiv(bcmul((string) $goods, (string) max(0, $total - $certificate)), (string) $total, 0);
    }

    /**
     * LP-12: the largest number of points an order takes.
     *
     * @param  array<int|string, int>  $rests  what is left of every line after the automatic discounts and the promo code
     * @param  int|null  $manual  a manual discount of the staff: it may not be left without money to take it from
     */
    public static function limit(int $balance, array $rests, int $percent, ?int $manual = null): int
    {
        $sum = array_sum($rests);
        $rows = count(array_filter($rests, fn (int $rest): bool => $rest > 0));
        $byPercent = (int) bcdiv(bcmul((string) $sum, (string) $percent), '10000', 0);
        $byRows = intdiv(max(0, $sum - (int) $manual - $rows * self::POINT_KOPECKS), self::POINT_KOPECKS);

        return max(0, min($balance, $byPercent, $byRows, intdiv(PointsAllocator::capacity($rests), self::POINT_KOPECKS)));
    }

    /**
     * LP-22: what a return takes back of the accrual.
     */
    public static function revocation(int $accrued, int $left, int $returnedNet, int $totalNet, bool $full): int
    {
        if ($full) {
            return $left;
        }

        return $totalNet <= 0 ? 0 : min($left, (int) bcdiv(bcmul((string) $accrued, (string) $returnedNet), (string) $totalNet, 0));
    }
}
