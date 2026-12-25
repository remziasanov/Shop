<?php

declare(strict_types=1);

namespace App\Services\Bundles;

/**
 * BN-28: one unit may be a row of the cart and a component of one or more bundles. Rows are served in the order they
 * were added; a row that does not fit gets a warning and a lower limit. Pure: no database.
 */
final class CartDemand
{
    /**
     * @param  list<array{id: int, qty: int, uses: array<string, int>}>  $rows  uses: unit key => pieces per one of the row
     * @param  array<string, array{available: int, name: string}>  $units  tracked units only
     * @return array<int, array{limit: int, unit: string}> row id => the most the row may take and the short unit's name
     */
    public function shortages(array $rows, array $units): array
    {
        $total = [];
        $bundled = [];

        foreach ($rows as $row) {
            foreach ($row['uses'] as $key => $per) {
                $total[$key] = ($total[$key] ?? 0) + $per * $row['qty'];
            }
        }

        foreach ($rows as $row) {
            if (count($row['uses']) > 1 || array_sum($row['uses']) > 1) {
                $bundled += array_fill_keys(array_keys($row['uses']), true);
            }
        }

        $left = [];
        $short = [];

        foreach ($rows as $row) {
            $limit = null;
            $unit = null;

            foreach ($row['uses'] as $key => $per) {
                if (! isset($units[$key])) {
                    continue;
                }

                $left[$key] ??= max($units[$key]['available'], 0);
                $possible = intdiv($left[$key], $per);

                if ($limit === null || $possible < $limit) {
                    $limit = $possible;
                    $unit = $key;
                }
            }

            // Only a shortage caused by sharing: a unit used by a bundle whose whole demand does not fit.
            if ($unit !== null && $row['qty'] > $limit && isset($bundled[$unit]) && $total[$unit] > $units[$unit]['available']) {
                $short[$row['id']] = ['limit' => $limit, 'unit' => $units[$unit]['name']];
            }

            $taken = $limit === null ? $row['qty'] : min($row['qty'], $limit);

            foreach ($row['uses'] as $key => $per) {
                if (isset($left[$key])) {
                    $left[$key] -= $per * $taken;
                }
            }
        }

        return $short;
    }
}
