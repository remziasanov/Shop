<?php

declare(strict_types=1);

use App\Enums\SalesMode;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\URL;

/*
 * NF-138: with bundles off, the catalog, the product page and the cart are byte for byte what they were before stage 33.
 *
 * The fixtures were rendered by this very test on the tree before the stage (main, aee1726) with
 * UPDATE_BUNDLE_FIXTURES=1. A later, deliberate change of one of these pages renews them the same way; review the diff
 * of the fixtures then. Only values that differ between two runs are normalised, as in CheckoutOffStateTest (the
 * checkout page is compared there).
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

    $page = (string) $this->withCookie('cart', $cart->token)->get($url)->assertOk()->getContent();
    $html = substr($page, (int) strpos($page, '<main'), (int) strrpos($page, '</main>') - (int) strpos($page, '<main'));

    $states = [];
    $html = (string) preg_replace_callback('/wire:snapshot="([^"]*)"/', function (array $match) use (&$states): string {
        $snapshot = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
        $states[] = $snapshot['memo']['name'].': '.implode(',', array_keys($snapshot['data']));

        return 'wire:snapshot=""';
    }, $html);
    $html = (string) preg_replace(
        ['/wire:(id|effects)="[^"]*"/', '/promo-input-\w+/', '/lw(-\d+)+/', '/eyJpdiI6[\w=+\/]+/', '/(name="_token" value=)"[^"]*"/', '/data-wl-owner="\w+"/', '/[0-9a-f]{40,64}/'],
        ['wire:$1=""', 'promo-input', 'lw', 'token', '$1""', 'data-wl-owner=""', 'hash'],
        $html,
    );
    $html .= "\n".implode("\n", $states)."\n";
    $fixture = __DIR__.'/../../fixtures/'.$name.'-before-bundles.html';

    if (getenv('UPDATE_BUNDLE_FIXTURES') === '1') {
        file_put_contents($fixture, $html);
    }

    // Livewire builds loop keys from a per-process counter and the view path (see CheckoutOffStateTest).
    $keys = fn (string $text): string => (string) preg_replace('/wire:key="lw[^"]*"/', 'wire:key="lw"', $text);

    expect($html)->toContain('<main', 'Товар')
        ->and($keys($html))->toBe($keys((string) file_get_contents($fixture)));
})->with([
    'catalog' => ['catalog', '/catalog'],
    'product' => ['product', '/product/tovar'],
    'cart' => ['cart', '/cart'],
]);
