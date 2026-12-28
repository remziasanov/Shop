<?php

declare(strict_types=1);

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Settings\SeoSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * CK-01, CK-12, CK-18: in the default (simple) mode the home page, a product card and the checkout with a cart are
 * byte-identical to the ones before the cookie choice, for a visitor without the cookie and with `cookie_consent=1`.
 * The fixtures in tests/Fixtures/stage35-cookie-baseline were recorded with this very file against main before stage 35
 * part 2 (it uses nothing that part added); run with UPDATE_COOKIE_BASELINE=1 only when a change of that markup is
 * intended. Part 3 (AX-02, D-382) is such a change, and the fixtures were re-recorded with it: skip link to the banner,
 * banner as a focusable region, screen-reader text, announcer and keyboard attributes; the cookies set, counters,
 * prices and visible words are unchanged.
 */
beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-24 12:00:00');
});

function cookieBaselineCart(): Cart
{
    metrika();
    setSettings(SeoSettings::class, [
        'head_code' => '<script>window.headCode=1</script>',
        'body_code' => '<script>window.bodyCode=1</script>',
    ]);
    legalSettings(['cookie_banner_enabled' => true]);

    $category = Category::factory()->create(['id' => 931, 'name' => 'Обувь', 'slug' => 'obuv', 'description' => '<p>Описание категории</p>']);
    $product = Product::factory()->inCategory($category)->create([
        'id' => 9301, 'name' => 'Ботинки', 'sku' => 'CK-1', 'brand' => 'Марка', 'short_description' => 'Описание',
        'description' => '<p>Текст</p>', 'base_price' => '500.00', 'stock_qty' => 5, 'is_featured' => true,
        'created_at' => Carbon::parse('2026-01-01'),
    ]);
    $cart = Cart::factory()->create(['id' => 931, 'token' => '00000000-0000-4000-8000-000000000931']);
    CartItem::factory()->forProduct($product)->create(['id' => 9311, 'cart_id' => $cart->id]);

    return $cart;
}

/** The whole response with random parts removed, and the names of the shop's source and consent cookies it sets. */
function cookieBaselineDocument(string $url, ?string $cookie, Cart $cart): string
{
    Cache::flush();
    $test = test();
    $test->withCookie('cart', $cart->token);
    $cookie === null ?: $test->withUnencryptedCookie('cookie_consent', $cookie);
    $response = $test->get($url.'?utm_source=ads')->assertOk();

    // Random per request, or dependent on the checkout path (Livewire keys hash the view path) and the Livewire build.
    $body = preg_replace([
        '~name="_token" value="[^"]*"~', '~name="csrf-token" content="[^"]*"~', '~home-(cat|bento)-[A-Za-z0-9]{6}~', '~promo-input-[A-Za-z0-9]{20}~',
        '~data-csrf="[^"]*"~', '~wire:snapshot="[^"]*"~', '~wire:effects="[^"]*"~', '~wire:id="[^"]*"~',
        '~wire:key="lw-[^"]*"~', '~livewire-[0-9a-f]{8}(?![0-9a-f])~', '~(livewire(?:\.min)?\.js\?id=)[0-9a-f]+~',
    ], [
        'name="_token" value="CSRF"', 'name="csrf-token" content="CSRF"', 'home-$1-ID', 'promo-input-ID',
        'data-csrf="CSRF"', 'wire:snapshot="X"', 'wire:effects="X"', 'wire:id="X"',
        'wire:key="lw-X"', 'livewire-X', '$1X',
    ], (string) $response->getContent());

    $cookies = collect($response->headers->getCookies())->map(fn ($c): string => $c->getName())
        ->intersect(['shop_src', 'cookie_consent', 'cookie_consent_until'])->sort()->implode(',');

    return $body."\ncookies: ".$cookies."\n";
}

it('serves the pages of the simple mode byte for byte as before the cookie choice (CK-01, CK-12, CK-18)', function (string $name, string $url, ?string $cookie): void {
    $body = cookieBaselineDocument($url, $cookie, cookieBaselineCart());
    $file = __DIR__.'/../../Fixtures/stage35-cookie-baseline/'.$name.'.txt';

    if (getenv('UPDATE_COOKIE_BASELINE') === '1') {
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $body);
    }

    expect($body)->toBe(file_get_contents($file));
})->with([
    ['home-unanswered', '/', null],
    ['home-accepted', '/', '1'],
    ['product-unanswered', '/product/botinki', null],
    ['product-accepted', '/product/botinki', '1'],
    ['checkout-unanswered', '/checkout', null],
    ['checkout-accepted', '/checkout', '1'],
]);
