<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Models\Customer;
use App\Models\Product;
use App\Models\TelegramAccount;
use App\Models\WishlistItem;
use App\Services\Wishlist\WishlistCookie;
use App\Services\Wishlist\WishlistMerger;
use App\Services\Wishlist\WishlistService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;

/**
 * WL-08: the guest favorites join the account at sign-in (password, registration and Mini App).
 */
function wlFavoritesOf(int $customerId): array
{
    return WishlistItem::query()->where('customer_id', $customerId)->orderByDesc('created_at')->orderByDesc('id')->pluck('product_id')->all();
}

function wlMergeRequest(string $cookie): Request
{
    return Request::create('/', cookies: [WishlistCookie::NAME => $cookie]);
}

it('moves the cookie into the list at a password sign-in and erases it', function (): void {
    $customer = makeCustomer(['email' => 'wish@example.com']);
    [$newest, $older, $held] = [sellable(), sellable(), sellable()];
    WishlistItem::factory()->create(['customer_id' => $customer->id, 'product_id' => $held->id, 'created_at' => now()->subDay()]);

    $response = wlWithCookie($this, [$newest->id, $older->id, $held->id, 999_999])
        ->post(route('customer.login.store'), ['email' => 'wish@example.com', 'password' => 'password-123'])
        ->assertRedirect();

    expect(wlFavoritesOf($customer->id))->toBe([$newest->id, $older->id, $held->id])
        ->and($response->getCookie(WishlistCookie::NAME, false)->getExpiresTime())->toBeLessThan(time());

    // Signing out copies nothing back into a cookie.
    $this->unencryptedCookies = [];
    Cookie::flushQueuedCookies();
    $out = $this->post(route('customer.logout'));
    expect($out->getCookie(WishlistCookie::NAME, false))->toBeNull();
});

it('fills the list up to 200, the newest of the cookie first, and repeating changes nothing', function (): void {
    $customer = makeCustomer();

    foreach (Product::factory()->count(WishlistService::CUSTOMER_LIMIT - 1)->create() as $product) {
        WishlistItem::factory()->create(['customer_id' => $customer->id, 'product_id' => $product->id]);
    }

    [$first, $second] = [sellable(), sellable()];
    $request = wlMergeRequest($first->id.'.'.$second->id);

    app(WishlistMerger::class)->merge($customer, $request);
    app(WishlistMerger::class)->merge($customer, $request);

    expect(WishlistItem::query()->where('customer_id', $customer->id)->count())->toBe(WishlistService::CUSTOMER_LIMIT)
        ->and($customer->wishlistItems()->where('product_id', $first->id)->exists())->toBeTrue()
        ->and($customer->wishlistItems()->where('product_id', $second->id)->exists())->toBeFalse();
    expect(Cookie::queued(WishlistCookie::NAME)->getValue())->toBe('');
});

it('merges at the sign-in that follows the registration code', function (): void {
    Mail::fake();
    $product = sellable();

    $register = $this->post(route('customer.register.store'), registrationBody());
    $register->assertRedirect();
    $code = lastSentCode();

    wlWithCookie($this, [$product->id])
        ->post(route('customer.confirm.store'), ['code' => $code])
        ->assertRedirect();

    $customer = Customer::query()->where('email', 'ivan.test@example.com')->firstOrFail();
    expect(wlFavoritesOf($customer->id))->toBe([$product->id]);
});

it('merges on the entry of the Mini App with a linked customer (CA-15 place)', function (): void {
    connectTelegramBot(['miniapp_enabled' => true, 'autologin_enabled' => true]);
    $customer = makeCustomer();
    TelegramAccount::factory()->create(['telegram_user_id' => 777, 'customer_id' => $customer->id, 'customer_auth_version' => $customer->auth_version]);
    $product = sellable();

    wlWithCookie($this, [$product->id])->postJson('/tg/session', ['initData' => tgInitData()])
        ->assertOk()->assertJson(['url' => '/tg/start']);
    nextRequest();
    $response = wlWithCookie($this, [$product->id])->get('/tg/start')->assertRedirect();

    expect(wlFavoritesOf($customer->id))->toBe([$product->id])
        ->and($response->getCookie(WishlistCookie::NAME, false)->getExpiresTime())->toBeLessThan(time());
});
