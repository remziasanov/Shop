<?php

declare(strict_types=1);

namespace App\Services\Bundles;

/**
 * BN-33, D-331: splits the total of a bundle line between its components by the largest remainder method, in kopecks.
 * Pure: no database. The shares always add up to the total.
 */
final class BundleAllocator
{
    /**
     * @param  list<array{base: int, units: int}>  $parts  base = price of a piece x quantity in one bundle; units = that
     *                                                     quantity (used only when every base is zero)
     * @return list<int> the share of each part, in the order of `$parts`
     */
    public function allocate(int $total, array $parts): array
    {
        if ($parts === []) {
            return [];
        }

        $bases = array_column($parts, 'base');
        $sum = array_sum($bases);

        if ($sum <= 0) {
            $bases = array_column($parts, 'units');
            $sum = max(array_sum($bases), 1);
        }

        $shares = [];
        $remainders = [];

        foreach ($bases as $position => $base) {
            // bcmath: the product of two amounts does not fit 64 bits.
            $product = bcmul((string) $total, (string) $base);
            $shares[$position] = (int) bcdiv($product, (string) $sum, 0);
            $remainders[$position] = (int) bcmod($product, (string) $sum);
        }

        $rest = $total - array_sum($shares);
        $order = array_keys($shares);
        usort($order, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($order, 0, max($rest, 0)) as $position) {
            $shares[$position]++;
        }

        return array_values($shares);
    }
}
