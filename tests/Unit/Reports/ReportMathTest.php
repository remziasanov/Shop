<?php

declare(strict_types=1);

use App\Services\Reports\ManualDiscountAllocator;
use App\Services\Reports\ReportFormat;
use App\Services\Reports\ReportPeriod;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-18 15:00:00', config('app.timezone')));
});

it('shares a manual discount in proportion and gives the remainder to the largest position (RP-04)', function (): void {
    $allocator = new ManualDiscountAllocator;

    expect($allocator->allocate([1 => 10000, 2 => 20000, 3 => 30000], 100))->toBe([1 => 16, 2 => 33, 3 => 51])
        // Equal amounts: the lower id takes the remainder.
        ->and($allocator->allocate([5 => 100, 3 => 100, 9 => 100], 10))->toBe([5 => 3, 3 => 4, 9 => 3])
        ->and($allocator->allocate([1 => 500], 900))->toBe([1 => 500])
        ->and($allocator->allocate([1 => 0, 2 => 0], 100))->toBe([1 => 0, 2 => 0])
        // Amounts whose product does not fit 64 bits.
        ->and(array_sum($allocator->allocate([1 => 999999999999, 2 => 999999999999], 999999999999)))->toBe(999999999999);
});

it('rounds the average half up and formats shares with one decimal (RP-04, RP-09)', function (): void {
    expect(ReportFormat::average(1001, 2))->toBe(501)
        ->and(ReportFormat::average(1000, 3))->toBe(333)
        ->and(ReportFormat::average(0, 0))->toBeNull()
        ->and(ReportFormat::percent(1, 8))->toBe('12,5 %')
        ->and(ReportFormat::percent(1, 0))->toBe('—')
        ->and(ReportFormat::percent(-1, 3))->toBe('−33,3 %')
        ->and(ReportFormat::change(150, 100))->toBe('+50,0 %')
        ->and(ReportFormat::change(50, 100))->toBe('−50,0 %')
        ->and(ReportFormat::change(10, 0))->toBe(__('reports.labels.new_value'));
});

it('builds the presets and their previous periods (RP-09)', function (string $preset, string $from, string $to): void {
    $period = ReportPeriod::make($preset);

    expect([$period->first(), $period->last()])->toBe([$from, $to]);
})->with([
    ['today', '2026-03-18', '2026-03-18'],
    ['yesterday', '2026-03-17', '2026-03-17'],
    ['7d', '2026-03-12', '2026-03-18'],
    ['30d', '2026-02-17', '2026-03-18'],
    ['this_month', '2026-03-01', '2026-03-18'],
    ['last_month', '2026-02-01', '2026-02-28'],
    ['quarter', '2026-01-01', '2026-03-18'],
    ['year', '2026-01-01', '2026-03-18'],
    ['nonsense', '2026-02-17', '2026-03-18'],
]);

it('limits a chosen period to 731 days up to today (RP-09)', function (): void {
    $long = ReportPeriod::make('custom', '2010-01-01', '2030-01-01');

    expect($long->last())->toBe('2026-03-18')
        ->and($long->days())->toBe(731)
        ->and(ReportPeriod::make('custom', '2026-03-10', '2026-03-01')->first())->toBe('2026-03-01')
        ->and(ReportPeriod::make('custom', 'x', '2026-03-01')->preset)->toBe('30d')
        ->and(ReportPeriod::make('7d')->previous()->first())->toBe('2026-03-05')
        ->and(ReportPeriod::make('7d')->previous()->last())->toBe('2026-03-11');
});

it('starts weeks on Monday and uses calendar months (RP-03)', function (): void {
    // 2026-03-15 is a Sunday, 2026-03-16 a Monday.
    expect(ReportPeriod::bucketOf('2026-03-15', 'week'))->toBe('2026-03-09')
        ->and(ReportPeriod::bucketOf('2026-03-16', 'week'))->toBe('2026-03-16')
        ->and(ReportPeriod::bucketOf('2026-03-31', 'month'))->toBe('2026-03-01')
        ->and(ReportPeriod::make('custom', '2026-02-27', '2026-03-02')->buckets('month'))->toBe(['2026-02-01', '2026-03-01'])
        ->and(ReportPeriod::make('custom', '2026-01-01', '2026-03-01')->defaultGranularity())->toBe('day')
        ->and(ReportPeriod::make('custom', '2025-06-01', '2026-03-01')->defaultGranularity())->toBe('week')
        ->and(ReportPeriod::make('custom', '2024-06-01', '2026-03-01')->defaultGranularity())->toBe('month');
});
