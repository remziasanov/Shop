<?php

declare(strict_types=1);

use App\Enums\SalesMode;
use App\Models\Category;
use App\Models\Product;

/*
 * NF-126: with everything of TZ section 42 off, the checkout page is what it was before stage 32.
 *
 * The fixture was first rendered on the tree before the stage (origin/main, 011522b). A later, deliberate change of the
 * checkout page renews it with UPDATE_CHECKOUT_FIXTURE=1; review the diff of the fixture then. The whole page is
 * compared, see {@see offStatePage()}.
 * Not covered: a signed-in customer and the Telegram mode (the test in CheckoutDeliveryTest compares those parts of the
 * state on the current tree only).
 */

const CHECKOUT_FIXTURE = __DIR__.'/../../fixtures/checkout-before-delivery.html';

it('renders the checkout page of before the stage while everything is off (NF-126)', function (): void {
    $this->withoutVite();
    $this->travelTo('2026-12-25 12:00:00');
    sales(['min_order_amount' => 0]);
    $product = Product::factory()->inCategory(Category::factory()->create(['name' => 'Категория', 'slug' => 'kategoriya']))->create([
        'name' => 'Товар', 'slug' => 'tovar', 'sku' => 'OFF-1', 'brand' => null, 'base_price' => '1000.00', 'stock_qty' => 10,
        'reserved_qty' => 0, 'sales_mode' => SalesMode::Both,
    ]);
    $cart = cartWith($product);

    $html = offStatePage((string) $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk()->getContent());

    if (getenv('UPDATE_CHECKOUT_FIXTURE') === '1') {
        file_put_contents(CHECKOUT_FIXTURE, $html);
    }

    expect($html)->toContain('data-total', 'storefront.checkout-form: ')
        ->and(offStateKeys($html))->toBe(offStateKeys((string) file_get_contents(CHECKOUT_FIXTURE)));
});
