<?php

declare(strict_types=1);

namespace App\Services\Reports;

/**
 * RP-04: shares the manual discount of an order between its positions in proportion to their amounts after the promo
 * code, in kopecks. The remainder of the division goes to the largest position (the lower id on a tie).
 */
final class ManualDiscountAllocator
{
    /**
     * @param  array<int, int>  $bases  item id => amount after the promo discount, kopecks
     * @return array<int, int> item id => share of the discount, kopecks; the shares add up to the discount
     */
    public function allocate(array $bases, int $discount): array
    {
        $shares = array_fill_keys(array_keys($bases), 0);
        $sum = array_sum($bases);

        if ($sum <= 0 || $discount === 0) {
            return $shares;
        }

        $discount = min($discount, $sum);
        $rest = $discount;
        $largest = null;

        foreach ($bases as $id => $base) {
            // bcmath: the product of two amounts does not fit 64 bits.
            $shares[$id] = (int) bcdiv(bcmul((string) $discount, (string) $base), (string) $sum, 0);
            $rest -= $shares[$id];

            if ($largest === null || $base > $bases[$largest] || ($base === $bases[$largest] && $id < $largest)) {
                $largest = $id;
            }
        }

        $shares[$largest] += $rest;

        return $shares;
    }
}
