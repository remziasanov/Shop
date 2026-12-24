<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Discounts\DiscountContext;
use App\Services\Discounts\DiscountEngine;
use App\Services\Discounts\DiscountLine;
use App\Services\Discounts\DiscountRuleRepository;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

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

it('adds the rule queries and one promo evaluation to a checkout submit with a code (DS-12, NF-92)', function (string $code, int $extra): void {
    ['socks' => $socks, 'shirt' => $shirt] = scenario38();
    $run = function () use ($socks, $shirt, $code): array {
        $cart = Cart::factory()->create();
        CartItem::factory()->forProduct($socks, 3)->create(['cart_id' => $cart->id]);
        CartItem::factory()->forProduct($shirt, 3)->create(['cart_id' => $cart->id]);
        $cart->forceFill(['promo_code' => $code])->save();
        $form = Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class);
        $this->travel(10)->seconds();
        resetFormGuard();
        fillCheckout($form);
        // The submit itself finds the cache of the rules cold.
        app(DiscountRuleRepository::class)->bump();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $form->call('submit')->assertHasNoErrors();
        DB::disableQueryLog();
        $queries = array_column(DB::getQueryLog(), 'query');

        return [
            'rules' => count(preg_grep('/from .discount_rule/', $queries)),
            'codes' => count(preg_grep('/from .promo_codes. where .code./', $queries)),
        ];
    };

    discountsOn(enabled: false);
    $off = $run();
    discountsOn();
    $cold = $run();

    expect($off['rules'])->toBe(0)
        ->and($cold['rules'])->toBeGreaterThan(0)
        ->and($cold['rules'])->toBeLessThanOrEqual(3)
        // One read of the code without the lock; a code that lost is not read again under it.
        ->and($cold['codes'] - $off['codes'])->toBe($extra);
})->with([
    'the code wins and is claimed' => ['SPRING10', 1],
    'the code loses' => ['MINI5', 0],
]);
