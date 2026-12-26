<?php

declare(strict_types=1);

use App\Services\Loyalty\LoyaltyCalculator;
use App\Services\Loyalty\PointsAllocator;

it('accrues whole points rounded down, with the multiplier (LP-03, LP-06)', function (): void {
    expect(LoyaltyCalculator::accrual(360000, 500, 100))->toBe(180)
        ->and(LoyaltyCalculator::accrual(199900, 500, 100))->toBe(99)
        ->and(LoyaltyCalculator::accrual(199900, 500, 200))->toBe(199)
        ->and(LoyaltyCalculator::accrual(360000, 500, 0))->toBe(0)
        ->and(LoyaltyCalculator::hundredths('5.00'))->toBe(500)
        ->and(LoyaltyCalculator::hundredths('1,5'))->toBe(150);
});

it('counts the base without the certificate part (LP-05)', function (): void {
    expect(LoyaltyCalculator::certificateBase(360000, 390000, 0))->toBe(360000)
        ->and(LoyaltyCalculator::certificateBase(100000, 130000, 65000))->toBe(50000)
        ->and(LoyaltyCalculator::certificateBase(100000, 0, 0))->toBe(0);
});

it('limits spending by the balance, the percent and one rouble a line (LP-12)', function (): void {
    expect(LoyaltyCalculator::limit(180, [1 => 150000, 2 => 50000], 30))->toBe(180)
        ->and(LoyaltyCalculator::limit(10000, [1 => 150000, 2 => 50000], 30))->toBe(600)
        // 99 % of two lines of 2 ₽ would leave less than a rouble: two points at most.
        ->and(LoyaltyCalculator::limit(100, [1 => 200, 2 => 200], 99))->toBe(2)
        ->and(LoyaltyCalculator::limit(100, [1 => 50], 99))->toBe(0)
        ->and(LoyaltyCalculator::limit(1000, [1 => 100000], 30, 99500))->toBe(4);
});

it('splits the discount in proportion, the remainder to the largest line, never below a rouble (LP-14)', function (): void {
    $allocator = new PointsAllocator;

    expect($allocator->allocate([1 => 150000, 2 => 50000], 18000))->toBe([1 => 13500, 2 => 4500])
        ->and($allocator->allocate([1 => 10000, 2 => 10000, 3 => 10000], 100))->toBe([1 => 34, 2 => 33, 3 => 33])
        ->and($allocator->allocate([1 => 150, 2 => 0, 3 => 1000], 900))->toBe([1 => 50, 2 => 0, 3 => 850])
        ->and(array_sum($allocator->allocate([1 => 101, 2 => 101, 3 => 5000], 4900)))->toBe(4900);
    expect(fn () => $allocator->allocate([1 => 100], 1))->toThrow(InvalidArgumentException::class);
});

it('takes back the accrual in proportion, all of the rest on a full return (LP-22)', function (): void {
    expect(LoyaltyCalculator::revocation(91, 91, 45500, 182000, false))->toBe(22)
        ->and(LoyaltyCalculator::revocation(91, 69, 136500, 182000, true))->toBe(69)
        ->and(LoyaltyCalculator::revocation(91, 10, 45500, 182000, false))->toBe(10);
});
