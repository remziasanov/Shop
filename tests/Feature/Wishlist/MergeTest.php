<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Enums\CategoryAccessMode;
use App\Enums\VerificationPurpose;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\TelegramAccount;
use App\Models\WishlistItem;
use App\Services\Catalog\CatalogVersion;
use App\Services\Wishlist\WishlistCookie;
use App\Services\Wishlist\WishlistMerger;
use App\Services\Wishlist\WishlistService;
use App\Settings\CatalogSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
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

it('merges only what the customer can see (WL-08)', function (): void {
    $customer = makeCustomer();
    $hidden = Category::factory()->create();
    $customer->group->forceFill(['category_access_mode' => CategoryAccessMode::AllExcept])->save();
    $customer->group->categories()->sync([$hidden->id]);
    CatalogVersion::bump();
    [$visible, $secret, $off, $gone] = [sellable(), sellable(['category_id' => $hidden->id]), sellable(['is_active' => false]), sellable()];
    $gone->delete();

    app(WishlistMerger::class)->merge($customer, wlMergeRequest(implode('.', [$visible->id, $secret->id, $off->id, $gone->id])));

    expect(wlFavoritesOf($customer->id))->toBe([$visible->id]);
});

it('merges at the sign-in by code (WL-08)', function (): void {
    Mail::fake();
    $customer = makeCustomer(['email' => 'code@example.com']);
    $product = sellable();

    $this->post(route('customer.login.send-code'), ['email' => 'code@example.com']);
    wlWithCookie($this, [$product->id])
        ->post(route('customer.login.verify'), ['code' => lastSentCode(VerificationPurpose::Login)])
        ->assertRedirect(route('account'));

    expect(wlFavoritesOf($customer->id))->toBe([$product->id]);
});

it('merges at the sign-in that follows a password reset (WL-08)', function (): void {
    Mail::fake();
    $customer = makeCustomer(['email' => 'reset@example.com']);
    $product = sellable();

    $this->post(route('customer.password.send-code'), ['email' => 'reset@example.com']);
    $this->post(route('customer.password.verify'), ['code' => lastSentCode(VerificationPurpose::PasswordReset)])
        ->assertRedirect(route('customer.password.reset'));
    wlWithCookie($this, [$product->id])
        ->post(route('customer.password.update'), ['password' => 'fresh-password-9', 'password_confirmation' => 'fresh-password-9'])
        ->assertRedirect(route('account'));

    expect(wlFavoritesOf($customer->id))->toBe([$product->id]);
});

it('drops the favorites of the previous Telegram user with the session (WL-08)', function (): void {
    connectTelegramBot(['miniapp_enabled' => true, 'autologin_enabled' => true]);
    $customer = makeCustomer();
    TelegramAccount::factory()->create(['telegram_user_id' => 888, 'customer_id' => $customer->id, 'customer_auth_version' => $customer->auth_version]);
    $product = sellable();

    $this->postJson('/tg/session', ['initData' => tgInitData()])->assertOk();
    nextRequest();
    $response = wlWithCookie($this, [$product->id])
        ->postJson('/tg/session', ['initData' => tgInitData(user: ['id' => 888, 'first_name' => 'Other'])])
        ->assertOk()->assertJson(['url' => '/']);

    expect($response->getCookie(WishlistCookie::NAME, false)->getExpiresTime())->toBeLessThan(time())
        ->and(wlFavoritesOf($customer->id))->toBe([]);
});

it('takes no /tg/start detour without something to merge (TM-13)', function (string $cookie, bool $enabled): void {
    connectTelegramBot(['miniapp_enabled' => true, 'autologin_enabled' => true]);
    $settings = app(CatalogSettings::class);
    $settings->wishlist_enabled = $enabled;
    $settings->save();
    $customer = makeCustomer();
    TelegramAccount::factory()->create(['telegram_user_id' => 777, 'customer_id' => $customer->id, 'customer_auth_version' => $customer->auth_version]);
    sellable();

    wlWithCookie($this, $cookie)->postJson('/tg/session', ['initData' => tgInitData()])
        ->assertOk()->assertJson(['url' => '/']);
})->with([
    'favorites switched off' => ['1', false],
    'a broken cookie' => ['abc', true],
    'no ids' => ['0.0', true],
]);

it('costs 3 queries for /favorites/state of a Telegram sign-in: the link check of TM-04 (NF-67)', function (): void {
    connectTelegramBot(['miniapp_enabled' => true, 'autologin_enabled' => true]);
    $customer = makeCustomer();
    TelegramAccount::factory()->create(['telegram_user_id' => 777, 'customer_id' => $customer->id, 'customer_auth_version' => $customer->auth_version]);
    WishlistItem::factory()->create(['customer_id' => $customer->id, 'product_id' => sellable()->id]);
    $this->postJson('/tg/session', ['initData' => tgInitData()])->assertOk();
    nextRequest();
    $this->getJson(route('favorites.state'))->assertOk();
    nextRequest();

    DB::enableQueryLog();
    $this->getJson(route('favorites.state'))->assertOk()->assertJson(['count' => 1]);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($count)->toBe(3);
});
