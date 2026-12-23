<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Enums\SalesMode;
use App\Models\Order;
use App\Models\TelegramAccount;

/**
 * AN-10: an address that opens a request never becomes the referrer of a page with the counter, and the contacts of the
 * visitor stay inside `ym-hide-content`.
 */
beforeEach(function (): void {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0, 'reservation_via_cart' => true]);
    metrika(['metrika_webvisor' => true], banner: false);
});

it('sends no referrer from the Mini App entry, neither by header nor by markup', function (): void {
    connectTelegramBot(['miniapp_enabled' => true]);

    $response = $this->get('/tg?to=o_3f2b8a1e-1111-4222-8333-123456789abc')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
    $html = $response->getContent();

    expect($html)->toContain('<meta name="referrer" content="no-referrer">')
        ->and(strpos($html, 'name="referrer"'))->toBeLessThan(strpos($html, 'telegram-web-app.js'));
});

it('sends no referrer through the redirect to the request and on «Спасибо»', function (): void {
    connectTelegramBot(['miniapp_enabled' => true]);
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $order = Order::factory()->withItems()->create(['telegram_account_id' => $account->id]);

    $this->withSession([...tgSession($account), 'telegram_start_hint' => 'o_'.$order->uuid])
        ->get(route('tg.start'))->assertRedirect(route('order.thanks', $order->uuid))->assertHeader('Referrer-Policy', 'no-referrer');

    foreach ([route('order.thanks', $order->uuid), route('order.thanks.session')] as $url) {
        $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('<meta name="referrer" content="no-referrer">', false);
    }
});

it('covers every address with a UUID, a missing page included, and leaves the others', function (): void {
    $customer = signInCustomer($this, makeCustomer());
    $order = Order::factory()->withItems()->create(['customer_id' => $customer->id]);

    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('<meta name="referrer" content="no-referrer">', false);
    $this->get('/order/'.fake()->uuid())->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer');
    $this->get('/?from='.$order->uuid)->assertHeader('Referrer-Policy', 'no-referrer');
    $this->get('/')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    $this->get('/go/no-such-link')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('does not start the counter after a secret referrer', function (): void {
    $html = $this->get('/')->getContent();

    expect($html)->toContain('window.shopSecretReferrer = ')->toContain('if (!window.shopSecretReferrer) {')
        ->and((string) file_get_contents(resource_path('js/analytics.js')))->toContain('window.shopSecretReferrer');
});

it('starts the counter of «Спасибо» without link tracking, click map and Webvisor (R3)', function (): void {
    $order = Order::factory()->withItems()->create();

    $this->get(route('order.thanks', $order->uuid))
        ->assertSee('"clickmap":false,"trackLinks":false,"accurateTrackBounce":true,"webvisor":false,"ecommerce":"dataLayer"', false);
    $this->get('/')->assertSee('"clickmap":true,"trackLinks":true,"accurateTrackBounce":true,"webvisor":true', false);
});

it('keeps the contacts of a signed-in customer inside hidden blocks on the product page', function (SalesMode $mode, array $attributes, string $form): void {
    signInCustomer($this, makeCustomer(['name' => 'Покупатель Скрытый', 'phone' => '+79007654321', 'email' => 'hidden@example.com']));
    $product = sellable(['sales_mode' => $mode, ...$attributes]);

    $html = $this->get(route('product.show', $product->slug))->assertOk()->getContent();

    expect($html)->toContain($form)->toContain('wire:snapshot')->toContain('hidden@example.com')
        ->and(outsideHiddenBlocks($html, 'hidden@example.com'))->toBe([])
        ->and(outsideHiddenBlocks($html, '9007654321'))->toBe([]);
})->with([
    'reservation' => [SalesMode::Both, ['stock_qty' => 5], 'data-action="reservation"'],
    'inquiry' => [SalesMode::Inquiry, ['stock_qty' => 5], 'data-action="inquiry"'],
    'back in stock' => [SalesMode::Cart, ['stock_qty' => 0], 'data-stock-subscription'],
]);

it('keeps the contacts inside hidden blocks at checkout and on the phone page', function (): void {
    $customer = signInCustomer($this, makeCustomer(['phone' => '+79007654321', 'email' => 'hidden@example.com']));
    $cart = cartWith(sellable(['sales_mode' => SalesMode::Cart, 'stock_qty' => 5]));
    $cart->forceFill(['customer_id' => $customer->id])->save();

    $html = $this->get(route('checkout'))->assertOk()->getContent();
    expect($html)->toContain('hidden@example.com')->and(outsideHiddenBlocks($html, 'hidden@example.com'))->toBe([])
        ->and(outsideHiddenBlocks($html, '9007654321'))->toBe([]);

    foreach (['checkout-form', 'phone-verification-panel'] as $view) {
        expect((string) file_get_contents(resource_path('views/livewire/storefront/'.$view.'.blade.php')))->toMatch('/class="ym-hide-content ym-disable-keys/');
    }
});
