<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\DB;

/**
 * NF-148, NF-151 (part 1a): with everything off the storefront makes no certificate query. The HTML of the pages is
 * covered by CheckoutOffStateTest and BundleOffStateTest.
 */
it('makes no certificate or points query on the storefront and in a checkout while off', function (): void {
    sales(['min_order_amount' => 0]);
    $cart = cartWith(sellable(['name' => 'Товар']));
    DB::enableQueryLog();

    $this->withCookie('cart', $cart->token)->get('/cart')->assertOk();
    $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk();
    app(OrderService::class)->createFromCart($cart, checkoutData());

    $queries = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql): bool => preg_match('/gift_certificate(?!_id)|loyalty_/', $sql) === 1);

    expect($queries->values()->all())->toBe([]);
});

it('shows nothing of certificates in the admin while off', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $html = (string) $this->get('/'.trim((string) config('shop.admin_path'), '/').'/marketing-messages')->getContent();
    expect($html)->not->toContain('certificates');
});
