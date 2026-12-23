<?php

declare(strict_types=1);

use App\Enums\SalesMode;
use App\Livewire\Storefront\CheckoutForm;
use App\Livewire\Storefront\InquiryForm;
use App\Livewire\Storefront\ReservationForm;
use App\Models\Order;
use App\Services\Analytics\PurchaseFlag;
use App\Settings\SeoSettings;

/**
 * The «Спасибо» page: purchase, goals and the address (AN-07, AN-08, AN-10, AN-11).
 */
beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0, 'reservation_hours' => 48, 'reservation_via_cart' => true]);
});

/** Places a request through the storefront form and returns the address of its «Спасибо» page. */
function placeThrough(string $form, ?array $params = null, ?SalesMode $mode = null, array $overrides = []): Order
{
    $product = sellable(['stock_qty' => 10, 'sales_mode' => $mode ?? SalesMode::Both, 'base_price' => '500.00', 'name' => 'Стол']);
    $component = livewireWithCart($form, $form === CheckoutForm::class ? cartWith($product) : null, $form === CheckoutForm::class ? [] : ['productId' => $product->id]);
    test()->travel(5)->seconds();

    foreach (['name' => 'Покупатель Секретный', 'phone' => '8 900 765-43-21', 'email' => 'secret@example.com', 'consent' => true, ...$overrides] as $key => $value) {
        $component->set($key, $value);
    }

    if ($form === CheckoutForm::class) {
        $component->set('delivery', 'samovyvoz')->set('payment', 'nalicnymi-pri-polucenii');
    }

    $component->call('submit')->assertHasNoErrors();

    return Order::query()->latest('id')->firstOrFail();
}

it('sends the purchase of an order once (AN-07, AN-08)', function (): void {
    metrika();
    $order = placeThrough(CheckoutForm::class, mode: SalesMode::Cart);

    expect(session(PurchaseFlag::KEY))->toBe([$order->uuid]);

    $html = $this->get(route('order.thanks', $order->uuid))->assertOk()->getContent();
    $blocks = ecBlocks($html);

    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]['kind'])->toBe('purchase')
        ->and($blocks[0]['goal'])->toBe('shop_order')
        ->and($blocks[0]['data']['purchase']['actionField'])->toMatchArray(['id' => $order->number])
        ->and($blocks[0]['raw'])->toContain('"revenue":500.00')->toContain('"price":500.00')
        ->and($blocks[0]['data']['purchase']['products'][0])->toMatchArray([
            'id' => (string) $order->items->first()->product_id, 'name' => 'Стол', 'quantity' => 1,
        ])
        // AN-10: nothing of the buyer in the analytics data.
        ->and($blocks[0]['raw'])->not->toContain('Секретный')->not->toContain('secret@')->not->toContain('765')->not->toContain($order->uuid);

    expect(ecBlocks($this->get(route('order.thanks', $order->uuid))->getContent()))->toBe([]);
});

it('sends nothing from a page opened without the form (a link from an e-mail, another device) (AN-07)', function (): void {
    metrika();
    $order = Order::factory()->withItems()->create();

    expect(ecBlocks($this->get(route('order.thanks', $order->uuid))->getContent()))->toBe([]);
});

it('counts a reservation as a purchase and an inquiry as a goal only (AN-07, AN-08)', function (): void {
    metrika();
    $reservation = placeThrough(ReservationForm::class);
    $blocks = ecBlocks($this->get(route('order.thanks', $reservation->uuid))->getContent());

    expect([$blocks[0]['kind'], $blocks[0]['goal']])->toBe(['purchase', 'shop_reservation']);

    resetFormGuard();
    $inquiry = placeThrough(InquiryForm::class, mode: SalesMode::Inquiry);
    $blocks = ecBlocks($this->get(route('order.thanks', $inquiry->uuid))->getContent());

    expect($blocks)->toHaveCount(1)->and([$blocks[0]['kind'], $blocks[0]['goal'], $blocks[0]['data']])->toBe(['goal', 'shop_inquiry', null]);
});

it('sends two purchases for a mixed checkout (AN-07, MR-11)', function (): void {
    metrika();
    $cart = cartWith(
        sellable(['stock_qty' => 5, 'sales_mode' => SalesMode::Cart, 'base_price' => '100.00']),
        sellable(['stock_qty' => 5, 'sales_mode' => SalesMode::Reservation, 'base_price' => '200.00']),
    );
    $component = livewireWithCart(CheckoutForm::class, $cart);
    $this->travel(5)->seconds();
    fillCheckout($component)->call('submit')->assertHasNoErrors();
    $order = Order::query()->whereNotNull('related_order_id')->orderBy('id')->firstOrFail();

    $blocks = ecBlocks($this->get(route('order.thanks', $order->uuid))->getContent());

    expect(array_column($blocks, 'goal'))->toBe(['shop_order', 'shop_reservation'])
        ->and($blocks[0]['data']['purchase']['actionField']['id'])->not->toBe($blocks[1]['data']['purchase']['actionField']['id']);
});

it('keeps the purchase out of a page without the counter and waits for the consent otherwise (AN-03, AN-07)', function (): void {
    $order = placeThrough(CheckoutForm::class, mode: SalesMode::Cart);
    expect(ecBlocks($this->get(route('order.thanks', $order->uuid))->getContent()))->toBe([]);

    metrika();
    resetFormGuard();
    $order = placeThrough(CheckoutForm::class, mode: SalesMode::Cart);
    $html = $this->get(route('order.thanks', $order->uuid))->getContent();

    // Without the consent there is no counter and no address of the service; the data stay in the page.
    expect($html)->toContain('data-pending')->not->toContain('mc.yandex.ru')->and(ecBlocks($html))->toHaveCount(1);
});

it('replaces the address before every counter, the hand-pasted one included (AN-10)', function (): void {
    metrika(banner: false);
    $seo = app(SeoSettings::class);
    $seo->head_code = '<script>window.handPasted = true;</script>';
    $seo->save();
    $order = placeThrough(CheckoutForm::class, mode: SalesMode::Cart);

    $html = $this->get(route('order.thanks', $order->uuid))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
    $head = substr($html, 0, (int) strpos($html, '</head>'));
    $replace = strpos($head, 'history.replaceState');

    expect($replace)->not->toBeFalse()
        ->and($replace)->toBeLessThan(strpos($head, 'handPasted'))
        ->and($replace)->toBeLessThan(strpos($html, 'mc.yandex.ru'))
        ->and($head)->toContain('<meta name="referrer" content="no-referrer">')
        ->and($head)->toContain('order\/thanks')
        ->and($html)->not->toContain('<noscript><div><img src="https://mc.yandex.ru')
        // Neither the address nor a link, a Livewire snapshot or a data attribute holds the UUID.
        ->and($html)->not->toContain($order->uuid)
        ->and($html)->toContain('ym-hide-content');
});

it('shows the remembered request on the replaced address, without events (AN-10)', function (): void {
    metrika(banner: false);
    $order = placeThrough(CheckoutForm::class, mode: SalesMode::Cart);
    $this->get(route('order.thanks', $order->uuid))->assertOk();

    $html = $this->get(route('order.thanks.session'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee($order->number)->assertSee('noindex', false)->getContent();

    expect(ecBlocks($html))->toBe([])->and($html)->not->toContain($order->uuid)->toContain('mc.yandex.ru/metrika/tag.js');
});

it('shows a general page on the replaced address without a remembered request (AN-10)', function (): void {
    Order::factory()->withItems()->create(['customer_name' => 'Чужой Покупатель']);

    $this->get(route('order.thanks.session'))->assertOk()
        ->assertSee('data-thanks-generic', false)->assertSee('Спасибо за обращение')->assertDontSee('Чужой Покупатель');
});

it('keeps the UUID addresses of the cabinet and of a missing order away from the counter (AN-10)', function (): void {
    metrika(banner: false);
    $customer = signInCustomer($this, makeCustomer());
    $order = Order::factory()->withItems()->create(['customer_id' => $customer->id]);

    $this->get(route('customer.orders.show', $order->uuid))->assertOk()
        ->assertDontSee('data-metrika', false)->assertSee('<meta name="referrer" content="no-referrer">', false);
    $this->get(route('customer.orders'))->assertOk()->assertDontSee('data-metrika', false);
    $this->get(route('customer.profile'))->assertOk()->assertSee('data-metrika', false)->assertSee('ym-hide-content', false);
    $this->get('/order/'.fake()->uuid())->assertNotFound()->assertDontSee('data-metrika', false);
});
