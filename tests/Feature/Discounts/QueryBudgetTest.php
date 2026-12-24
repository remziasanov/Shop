<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Models\CustomerGroup;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Discounts\DiscountContext;
use App\Services\Discounts\DiscountEngine;
use App\Services\Discounts\DiscountLine;
use App\Services\Discounts\DiscountRuleRepository;
use Illuminate\Support\Facades\DB;

/**
 * NF-92: cart and checkout get at most 3 extra queries on a cold cache of rules and none on a warm one.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('adds no more than the three rule queries to the cart and the checkout (NF-92)', function (string $route): void {
    ['socks' => $socks, 'shirt' => $shirt] = scenario38();
    $cart = cartWith($socks, $shirt);
    $run = function () use ($route, $cart): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withCookie('cart', $cart->token)->get(route($route))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    discountsOn(enabled: false);
    $run(); // warm the other caches
    $off = $run();

    discountsOn();
    $run(); // saving the settings drops the menu caches; warm them before measuring the rules
    app(DiscountRuleRepository::class)->bump();
    $cold = $run();
    $warm = $run();

    expect($cold - $off)->toBeLessThanOrEqual(3)->and($warm)->toBe($off);
})->with(['cart', 'checkout']);

it('reads the rules once and calculates a large cart from the cache without queries (DS-13)', function (): void {
    discountsOn();
    foreach (range(1, 50) as $i) {
        discountRule(['value' => '1.00', 'stackable' => true, 'priority' => $i]);
    }
    $lines = array_map(fn (int $i): DiscountLine => new DiscountLine($i, $i, null, null, null, 3, 1000 + $i), range(1, 100));
    $repository = app(DiscountRuleRepository::class);
    $count = function (callable $work): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $work = function () use ($repository, $lines): void {
        $result = app(DiscountEngine::class)->evaluate($lines, $repository->active(), app(AutoDiscounts::class)->context(CustomerGroup::guest()->id, OrderChannel::Web));
        expect($result->rules)->toHaveCount(50);
    };
    $repository->bump();
    CustomerGroup::guest();

    $cold = $count(fn () => $repository->active());
    $work();

    // Rules, targets (none of these rules has any) and groups; then only the cache.
    expect($cold)->toBeLessThanOrEqual(3)
        ->and($count(fn () => $repository->active()))->toBe(0)
        ->and($count(fn () => app(DiscountEngine::class)->evaluate($lines, $repository->active(), new DiscountContext(1, OrderChannel::Web, now()))))->toBe(0);
});
