<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';

use App\Enums\CategoryAccessMode;
use App\Enums\StorefrontSection;
use App\Models\Category;
use App\Models\Product;
use App\Models\WishlistItem;
use App\Services\Wishlist\WishlistCookie;
use App\Settings\CatalogSettings;
use App\Support\TelegramMode;
use Illuminate\Support\Facades\Route;

/**
 * WL-03, WL-04, WL-09: favorites of a guest live in the `shop_wl` cookie.
 */
it('adds and removes a product with a plain cookie for 180 days (WL-03, WL-04)', function (): void {
    [$first, $second] = [sellable(), sellable()];

    $response = $this->postJson(route('favorites.toggle'), ['product_id' => $first->id])
        ->assertOk()
        ->assertExactJson(['ids' => [$first->id], 'count' => 1, 'added' => true]);

    $cookie = $response->getCookie(WishlistCookie::NAME, false);

    expect($cookie->getValue())->toBe((string) $first->id)
        ->and($cookie->isHttpOnly())->toBeFalse()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(179)->getTimestamp())
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    $response = wlWithCookie($this, [$first->id])->postJson(route('favorites.toggle'), ['product_id' => $second->id])
        ->assertExactJson(['ids' => [$second->id, $first->id], 'count' => 2, 'added' => true]);
    expect(wlCookieValue($response))->toBe($second->id.'.'.$first->id);

    $response = wlWithCookie($this, [$second->id, $first->id])->postJson(route('favorites.toggle'), ['product_id' => $second->id])
        ->assertExactJson(['ids' => [$first->id], 'count' => 1, 'added' => false]);
    expect(wlCookieValue($response))->toBe((string) $first->id)
        // WL-03: nothing is written to the database for a guest.
        ->and(WishlistItem::query()->count())->toBe(0);
});

it('refuses the 51st product with 422 but still removes one (WL-04)', function (): void {
    $product = sellable();
    $ids = range(1000, 1049);

    wlWithCookie($this, $ids)->postJson(route('favorites.toggle'), ['product_id' => $product->id])
        ->assertStatus(422)
        ->assertJson(['message' => 'В избранном уже 50 товаров — уберите лишние']);

    wlWithCookie($this, $ids)->postJson(route('favorites.toggle'), ['product_id' => 1000])
        ->assertOk()->assertJson(['count' => 49, 'added' => false]);
});

it('treats a broken or oversized cookie as empty and erases it (WL-03)', function (string $value): void {
    $product = sellable();

    $response = wlWithCookie($this, $value)->get(route('favorites'))->assertOk()->assertSee('data-wl-empty', false);
    expect($response->getCookie(WishlistCookie::NAME, false)->getExpiresTime())->toBeLessThan(time())
        ->and(wlCookieValue($response))->toBeEmpty();

    $response = wlWithCookie($this, $value)->postJson(route('favorites.toggle'), ['product_id' => $product->id])
        ->assertOk()->assertJson(['ids' => [$product->id], 'count' => 1]);
    expect(wlCookieValue($response))->toBe((string) $product->id);
})->with([
    'letters' => '1.abc',
    'minus' => '-1',
    'too many ids' => implode('.', range(1, 51)),
    'too long' => implode('.', array_fill(0, 50, '12345678901234')),
]);

it('adds only a product the visitor sees, as its direct link does (WL-04, WL-11)', function (): void {
    $hidden = Category::factory()->create();
    $inHidden = sellable(['category_id' => $hidden->id]);
    $inactive = sellable(['is_active' => false]);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);

    foreach ([$inHidden->id, $inactive->id, 999_999] as $id) {
        $this->postJson(route('favorites.toggle'), ['product_id' => $id])->assertNotFound();
    }

    // Removing works for any id of the own list.
    wlWithCookie($this, [$inHidden->id])->postJson(route('favorites.toggle'), ['product_id' => $inHidden->id])
        ->assertOk()->assertJson(['ids' => [], 'count' => 0]);
});

it('validates the product id and keeps CSRF protection on the route', function (): void {
    $this->postJson(route('favorites.toggle'), ['product_id' => 'abc'])->assertUnprocessable();

    $route = Route::getRoutes()->getByName('favorites.toggle');
    expect($route->gatherMiddleware())->toContain('web')->and($route->excludedMiddleware())->toBe([]);
});

it('answers a guest state request with an empty private 204 (WL-04)', function (): void {
    $response = $this->getJson(route('favorites.state'))->assertNoContent();

    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('limits the toggle to 30 requests a minute per client network (WL-09)', function (): void {
    $product = sellable();

    foreach (range(1, 30) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.$i])
            ->postJson(route('favorites.toggle'), ['product_id' => $product->id])->assertOk();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ffff'])
        ->postJson(route('favorites.toggle'), ['product_id' => $product->id])
        ->assertStatus(429)->assertJson(['message' => __('wishlist.errors.throttled')]);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
        ->postJson(route('favorites.toggle'), ['product_id' => $product->id])->assertOk();
});

it('is gone when the shop switches it off (NF-68)', function (): void {
    $settings = app(CatalogSettings::class);
    $settings->wishlist_enabled = false;
    $settings->save();
    $product = sellable();

    $this->get(route('favorites'))->assertNotFound();
    $this->postJson(route('favorites.toggle'), ['product_id' => $product->id])->assertNotFound();
    $this->getJson(route('favorites.state'))->assertNotFound();
    $this->get(route('product.show', $product->slug))->assertOk()
        ->assertDontSee('data-wl', false);
});

it('is closed to a group without the catalog section (WL-01)', function (): void {
    $product = sellable();
    configureGuest(['visible_sections' => [StorefrontSection::Search]]);

    $this->get(route('favorites'))->assertRedirect(route('customer.login'));
    $this->postJson(route('favorites.toggle'), ['product_id' => $product->id])->assertNotFound();
    $this->get('/')->assertOk()->assertDontSee('data-wl', false);
    expect(Product::query()->count())->toBe(1);
});

it('limits the toggle per Telegram user in the Mini App, whatever the network (WL-09)', function (): void {
    $product = sellable();
    $this->withSession([TelegramMode::SESSION_KEY => true, TelegramMode::USER_KEY => 777]);

    foreach (range(1, 30) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i])
            ->postJson(route('favorites.toggle'), ['product_id' => $product->id])->assertOk();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.200'])
        ->postJson(route('favorites.toggle'), ['product_id' => $product->id])->assertStatus(429);
});

it('rejects a toggle without a CSRF token with 419 and accepts it with one (WL-04)', function (): void {
    $product = sellable();
    // The CSRF middleware is skipped when the application runs in the "testing" environment.
    app()->detectEnvironment(fn (): string => 'local');

    $this->post(route('favorites.toggle'), ['product_id' => $product->id])->assertStatus(419);
    $this->withSession(['_token' => 'csrf-token'])
        ->post(route('favorites.toggle'), ['product_id' => $product->id, '_token' => 'csrf-token'])
        ->assertOk();
});

it('drops digit runs that are no ids instead of saturating them (WL-03)', function (): void {
    $product = sellable();
    $value = '99999999999999999999999.1234567890123456789.'.$product->id.'.999999999999999999';

    expect(app(WishlistCookie::class)->parse($value))->toBe([$product->id, 999999999999999999]);

    $response = wlWithCookie($this, '99999999999999999999999')->postJson(route('favorites.toggle'), ['product_id' => $product->id])
        ->assertOk()->assertJson(['ids' => [$product->id], 'count' => 1]);
    expect(wlCookieValue($response))->toBe((string) $product->id);
});

it('sends a guest page past the end back to the list (WL-06)', function (): void {
    $product = sellable();

    wlWithCookie($this, [$product->id])->get(route('favorites', ['page' => 3]))->assertRedirect(route('favorites'));
    $this->unencryptedCookies = [];
    $this->get(route('favorites', ['page' => 3]))->assertRedirect(route('favorites'));
});
