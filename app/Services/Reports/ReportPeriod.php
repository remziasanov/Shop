<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * RP-09: a range of whole days in the application time zone, with the preset, granularity and comparison rules.
 */
final class ReportPeriod
{
    public const MAX_DAYS = 731;

    public const PRESETS = ['today', 'yesterday', '7d', '30d', 'this_month', 'last_month', 'quarter', 'year', 'custom'];

    public const GRANULARITIES = ['day', 'week', 'month'];

    public function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to, public readonly string $preset = 'custom') {}

    public static function make(?string $preset, ?string $from = null, ?string $to = null): self
    {
        $today = CarbonImmutable::now()->startOfDay();
        $preset = in_array($preset, self::PRESETS, true) ? $preset : '30d';

        if ($preset === 'custom') {
            $start = self::parse($from);
            $end = self::parse($to);

            if ($start === null || $end === null) {
                return self::make('30d');
            }

            if ($start > $end) {
                [$start, $end] = [$end, $start];
            }

            $end = $end->min($today);
            $start = $start->min($end)->max($end->subDays(self::MAX_DAYS - 1));

            return new self($start, $end, 'custom');
        }

        [$start, $end] = match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            '7d' => [$today->subDays(6), $today],
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->startOfMonth()->subMonth(), $today->startOfMonth()->subDay()],
            'quarter' => [$today->startOfQuarter(), $today],
            'year' => [$today->startOfYear(), $today],
            default => [$today->subDays(29), $today],
        };

        return new self($start, $end, $preset);
    }

    public function first(): string
    {
        return $this->from->format('Y-m-d');
    }

    public function last(): string
    {
        return $this->to->format('Y-m-d');
    }

    public function days(): int
    {
        return (int) round($this->from->diffInDays($this->to)) + 1;
    }

    /** The period of the same length right before this one. */
    public function previous(): self
    {
        $end = $this->from->subDay();

        return new self($end->subDays($this->days() - 1), $end);
    }

    public function defaultGranularity(): string
    {
        return match (true) {
            $this->days() <= 62 => 'day',
            $this->days() <= 366 => 'week',
            default => 'month',
        };
    }

    public function granularity(?string $chosen): string
    {
        return in_array($chosen, self::GRANULARITIES, true) ? $chosen : $this->defaultGranularity();
    }

    /** The first day of the bucket (ISO week from Monday, calendar month) that holds `$day`. */
    public static function bucketOf(string $day, string $granularity): string
    {
        if ($granularity === 'day') {
            return $day;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, (string) config('app.timezone'));
        assert($date instanceof CarbonImmutable);

        return ($granularity === 'week' ? $date->startOfWeek(CarbonInterface::MONDAY) : $date->startOfMonth())->format('Y-m-d');
    }

    /**
     * All buckets of the period, those without sales included.
     *
     * @return list<string> the first day of each bucket
     */
    public function buckets(string $granularity): array
    {
        $buckets = [];

        for ($day = $this->from; $day <= $this->to; $day = $day->addDay()) {
            $bucket = self::bucketOf($day->format('Y-m-d'), $granularity);
            $buckets[$bucket] = $bucket;
        }

        return array_values($buckets);
    }

    public static function bucketLabel(string $bucket, string $granularity): string
    {
        $date = CarbonImmutable::parse($bucket);

        return match ($granularity) {
            'month' => $date->format('m.Y'),
            'week' => $date->format('d.m').'–'.$date->addDays(6)->format('d.m'),
            default => $date->format('d.m.Y'),
        };
    }

    private static function parse(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, (string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable ? $date : null;
    }
}
