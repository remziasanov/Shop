<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Support\Money;

/**
 * RP-04, RP-09: derived figures and their display, in integer arithmetic.
 */
final class ReportFormat
{
    /** Revenue per order, rounded half up to a kopeck; null without orders. */
    public static function average(int $revenue, int $orders): ?int
    {
        return $orders > 0 ? intdiv(2 * $revenue + $orders, 2 * $orders) : null;
    }

    public static function money(?int $kopecks): string
    {
        return $kopecks === null ? '—' : Money::format($kopecks);
    }

    /** Part of the whole with one decimal, «12,5 %»; «—» for an empty whole. */
    public static function percent(int $part, int $whole): string
    {
        if ($whole === 0) {
            return '—';
        }

        $tenths = intdiv(2000 * abs($part) + abs($whole), 2 * abs($whole));
        $sign = $tenths !== 0 && ($part < 0) !== ($whole < 0) ? '−' : '';

        return $sign.intdiv($tenths, 10).','.($tenths % 10).' %';
    }

    /** RP-09: the change against the previous period; «новое» when there was nothing. */
    public static function change(int $now, int $before): string
    {
        if ($before === 0) {
            return $now === 0 ? '0,0 %' : __('reports.labels.new_value');
        }

        $percent = self::percent($now - $before, $before);

        return $now > $before ? '+'.$percent : $percent;
    }
}
