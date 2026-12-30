<?php

declare(strict_types=1);

use App\Enums\SalesMode;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\URL;

/*
 * NF-138: with bundles off, the catalog, the product page and the cart are what they were before stage 33.
 *
 * The fixtures were first rendered on the tree before the stage (main, aee1726). A later, deliberate change of one of
 * these pages renews them with UPDATE_BUNDLE_FIXTURES=1; review the diff of the fixtures then. The whole page is
 * compared, see {@see offStatePage()} (the checkout page is compared in CheckoutOffStateTest).
 */

it('renders the page of before the stage while bundles are off (NF-138)', function (string $name, string $url): void {
    $this->withoutVite();
    $this->travelTo('2026-12-25 12:00:00');
    config(['app.url' => 'http://localhost']);
    URL::forceRootUrl('http://localhost');
    URL::forceScheme('http');
    sales(['min_order_amount' => 0]);
    $category = Category::factory()->create(['id' => 931, 'name' => 'Категория', 'slug' => 'kategoriya', 'description' => null]);
    $product = Product::factory()->inCategory($category)->create([
        'id' => 9301, 'name' => 'Товар', 'slug' => 'tovar', 'sku' => 'OFF-1', 'brand' => null, 'base_price' => '1000.00', 'stock_qty' => 10,
        'reserved_qty' => 0, 'sales_mode' => SalesMode::Both, 'short_description' => 'Кратко', 'description' => 'Текст',
        'created_at' => '2026-01-01 00:00:00',
    ]);
    $cart = cartWith($product);

    $html = offStatePage((string) $this->withCookie('cart', $cart->token)->get($url)->assertOk()->getContent());
    $fixture = __DIR__.'/../../fixtures/'.$name.'-before-bundles.html';

    if (getenv('UPDATE_BUNDLE_FIXTURES') === '1') {
        file_put_contents($fixture, $html);
    }

    expect($html)->toContain('<main', 'Товар')
        ->and(offStateKeys($html))->toBe(offStateKeys((string) file_get_contents($fixture)));
})->with([
    'catalog' => ['catalog', '/catalog'],
    'product' => ['product', '/product/tovar'],
    'cart' => ['cart', '/cart'],
]);
