<?php

declare(strict_types=1);

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Services\Cart\CartService;
use Illuminate\Support\Facades\DB;

/*
 * NF-141: what a bundle adds to the queries of a page.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** @return list<string> */
function bundleQueries(Closure $work): array
{
    $work();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

it('adds no query to a list of products', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $list = fn () => $this->get('/catalog')->assertOk();
    $with = count(bundleQueries($list));
    $bundle->update(['is_active' => false]);
    // The same page without the bundle, with one more ordinary product in its place.
    sellable(['name' => 'Ещё товар']);

    expect($with)->toBeLessThanOrEqual(count(bundleQueries($list)));
});

it('adds at most five queries to the page of a bundle', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $colour = optionWith('Цвет', ['красный']);
    $variant = variantOf(variantCard([], $colour), [$colour->values[0]], ['stock_qty' => 9]);
    $mixed = makeBundle([[$turka, 1], [$variant, 2]]);
    $page = fn (Product $product): int => count(bundleQueries(fn () => $this->get('/product/'.$product->refresh()->slug)->assertOk()));
    $plain = $page($turka);

    // The add-to-cart and reservation forms ask about the same card within the request: one quote serves them.
    expect($page($bundle) - $plain)->toBeLessThanOrEqual(5)
        ->and($page($mixed) - $plain)->toBeLessThanOrEqual(5);
});

it('adds at most three queries to a cart with bundles, whatever their number', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'spoon' => $spoon, 'coffee' => $coffee] = coffeeSet();
    $colour = optionWith('Цвет', ['красный']);
    $variant = variantOf(variantCard([], $colour), [$colour->values[0]], ['stock_qty' => 9]);
    $others = [makeBundle([[$variant, 2]]), makeBundle([[$spoon, 3], [$turka, 1]])];
    $summary = function (array $products): array {
        $cart = Cart::factory()->create();

        foreach ($products as $product) {
            CartItem::factory()->forProduct($product->refresh())->create(['cart_id' => $cart->id]);
        }

        return bundleQueries(fn () => app(CartService::class)->summary($cart->refresh()));
    };
    $plain = count($summary([$turka, $spoon, $coffee]));

    expect(count($summary([$bundle, $spoon, $coffee])) - $plain)->toBeLessThanOrEqual(3)
        ->and(count($summary([$bundle, ...$others])) - $plain)->toBeLessThanOrEqual(3);
});
