<?php

declare(strict_types=1);

use App\Enums\GiftCertificateStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderCreated;
use App\Exceptions\CartChangedException;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;
use App\Support\Money;
use App\Support\OrderTenderLines;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/sales.php';

beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    certificatesOn();
});

/** The mount of a component test has no session, without which the viewer is a guest. */
function asCustomerRequest(Customer $customer): void
{
    test()->actingAs($customer, 'customer');
    app()->forgetScopedInstances();
    app()->rebinding('request', fn ($app, $request) => $request->setLaravelSession($app['session.store']));
    request()->setLaravelSession(app('session.store'));
}

/** A cart of one product of `$rubles` with the certificate applied. */
function certificateCart(GiftCertificate $certificate, string $rubles = '1000.00')
{
    $cart = cartWith(sellable(['name' => 'Товар', 'base_price' => $rubles]));
    $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();

    return $cart;
}

function placeOrder($cart, ?int $shown = null): Order
{
    $data = checkoutData();
    $data = new (get_class($data))(...array_merge(get_object_vars($data), ['shownCertificate' => $shown]));

    return app(OrderService::class)->createFromCart($cart, $data);
}

it('offers a named certificate to its owner and applies it without a code (GC-10, GC-07)', function (): void {
    $owner = Customer::factory()->create();
    $certificate = issueCertificate(['amount' => 40000, 'customerId' => $owner->id]);
    $cart = cartWith(sellable(['name' => 'Товар']));
    $cart->forceFill(['customer_id' => $owner->id])->save();

    asCustomerRequest($owner);
    Livewire::test(CheckoutForm::class)
        ->assertSee($certificate->maskedCode())
        ->call('applyOwnCertificate', $certificate->id)
        ->assertHasNoErrors()->assertSee(__('certificates.tender.due'));
    expect($cart->refresh()->gift_certificate_id)->toBe($certificate->id);

    // Someone else's id does nothing.
    $foreign = issueCertificate(['customerId' => Customer::factory()->create()->id]);
    asCustomerRequest($owner);
    Livewire::test(CheckoutForm::class)->call('applyOwnCertificate', $foreign->id)->assertHasErrors('certificate');
    expect($cart->refresh()->gift_certificate_id)->toBe($certificate->id);
});

it('pays part of an order, keeps the total and records the snapshot (GC-12, GC-14, GC-15)', function (): void {
    $certificate = issueCertificate(['amount' => 40000]);
    $cart = certificateCart($certificate);

    $order = placeOrder($cart);

    expect($order->total)->toBe('1000.00')
        ->and($order->certificate_amount)->toBe('400.00')
        ->and($order->gift_certificate_id)->toBe($certificate->id)
        ->and($order->payment_status)->toBe(PaymentStatus::Partial)
        ->and($order->payment_method)->not->toBe(__('certificates.payment_method'))
        ->and(PaymentSummary::of($order)->remaining())->toBe(60000)
        ->and($certificate->refresh()->balance)->toBe('0.00')
        ->and($certificate->status)->toBe(GiftCertificateStatus::Used)
        ->and($certificate->transactions()->where('order_id', $order->id)->sum('amount'))->toEqual(-400)
        ->and($cart->refresh()->gift_certificate_id)->toBeNull()
        ->and(OrderTenderLines::for($order))->toBe([
            ['label' => __('certificates.tender.paid', ['code' => $certificate->maskedCode()]), 'value' => '−'.Money::format(40000)],
            ['label' => __('certificates.tender.due'), 'value' => Money::format(60000)],
        ]);
});

it('covers an order whole: paid, the certificate is the payment method and the rest stays (GC-12, GC-13)', function (): void {
    $certificate = issueCertificate(['amount' => 300000]);

    $order = placeOrder(certificateCart($certificate, '2600.00'), 260000);

    expect($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->paid_at)->not->toBeNull()
        ->and($order->paid_amount)->toBe('0.00')
        ->and($order->payment_method)->toBe(__('certificates.payment_method'))
        ->and(PaymentSummary::of($order)->notRequired())->toBeFalse()
        ->and($certificate->refresh()->balance)->toBe('400.00')
        ->and($certificate->status)->toBe(GiftCertificateStatus::Active);
});

it('creates nothing when the amount differs from the one shown (GC-14)', function (int $shown): void {
    $certificate = issueCertificate(['amount' => 50000]);
    $cart = certificateCart($certificate);

    expect(fn () => placeOrder($cart, $shown))->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(0)
        ->and($certificate->refresh()->balance)->toBe('500.00')
        ->and($cart->refresh()->items()->count())->toBe(1);
})->with([40000, 100000, 0]);

it('fails closed on a certificate that became unusable after it was shown (GC-14)', function (Closure $break): void {
    $certificate = issueCertificate(['amount' => 50000]);
    $cart = certificateCart($certificate);
    $break($certificate);

    expect(fn () => placeOrder($cart, 50000))->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(0);
})->with([
    'blocked' => [fn (GiftCertificate $c) => $c->forceFill(['status' => GiftCertificateStatus::Blocked])->save()],
    'expired' => [fn (GiftCertificate $c) => $c->forceFill(['expires_at' => now()->subDay()])->save()],
    'bound to another' => [fn (GiftCertificate $c) => $c->forceFill(['customer_id' => Customer::factory()->create()->id])->save()],
    'switched off' => [fn () => certificatesOn(['certificates_enabled' => false])],
]);

it('takes a named certificate only in an order of its own customer (GC-07)', function (): void {
    $owner = Customer::factory()->create();
    $certificate = issueCertificate(['amount' => 50000, 'customerId' => $owner->id]);

    // A guest with the code is refused.
    expect(fn () => placeOrder(certificateCart($certificate)))->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(0)->and($certificate->refresh()->balance)->toBe('500.00');
});

it('pays the order of the owner with the named certificate (GC-07)', function (): void {
    $owner = Customer::factory()->create();
    $certificate = issueCertificate(['amount' => 50000, 'customerId' => $owner->id]);
    asCustomerRequest($owner);
    $cart = certificateCart($certificate);
    $cart->forceFill(['customer_id' => $owner->id])->save();

    Livewire::test(CheckoutForm::class)
        ->assertSee(__('certificates.tender.due'))
        ->set('name', 'Иван')->set('phone', '89001234567')->set('consent', true)
        ->tap(fn () => $this->travel(10)->seconds())
        ->call('submit')->assertHasNoErrors();

    $order = Order::query()->sole();
    expect($order->customer_id)->toBe($owner->id)->and($order->certificate_amount)->toBe('500.00');
});

it('ignores the certificate of a cart while certificates are off and nothing was shown (GC-01)', function (): void {
    $certificate = issueCertificate(['amount' => 50000]);
    $cart = certificateCart($certificate);
    certificatesOn(['certificates_enabled' => false]);

    expect(placeOrder($cart)->certificate_amount)->toBe('0.00')->and($certificate->refresh()->balance)->toBe('500.00');
});

it('costs at most the certificate queries of NF-151 in a checkout', function (): void {
    $count = function (bool $with): int {
        $cart = cartWith(sellable(['name' => 'Товар '.($with ? 'с' : 'без')]));

        if ($with) {
            $cart->forceFill(['gift_certificate_id' => issueCertificate(['amount' => 40000])->id])->save();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OrderService::class)->createFromCart($cart, checkoutData());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // The letters of the new order are not part of it.
    Queue::fake();
    Event::fake([OrderCreated::class]);
    // Warms the settings and the catalogue caches.
    $count(false);
    $plain = $count(false);

    // The lock, the update and the journal row, then the order columns and the cart.
    expect($count(true) - $plain)->toBe(5);
});

it('applies a code in the checkout and keeps it out of the state and the page (GC-10, NF-153)', function (): void {
    $certificate = issueCertificate(['amount' => 40000]);
    $code = certificateCode($certificate);
    $cart = cartWith(sellable(['name' => 'Товар']));

    $component = Livewire::withCookies(['cart' => $cart->token])->test(CheckoutForm::class)
        ->assertSee(__('certificates.checkout.title'))
        ->call('applyCertificate', $code)
        ->assertHasNoErrors()
        ->assertSee($certificate->maskedCode())
        ->assertSee(__('certificates.tender.due'))
        ->assertDontSee($code)
        ->assertDontSee(chunk_split($code, 4, '-'));

    expect($cart->refresh()->gift_certificate_id)->toBe($certificate->id)
        ->and($component->get('shownTargets')[0])->toBe('40000')
        ->and(json_encode($component->snapshot))->not->toContain($code);

    $component->call('removeCertificate')->assertDontSee($certificate->maskedCode());
    expect($cart->refresh()->gift_certificate_id)->toBeNull();
});

it('stays on the checkout when the balance changed between the page and the submit (GC-14)', function (): void {
    $certificate = issueCertificate(['amount' => 40000]);
    $cart = certificateCart($certificate);

    $component = Livewire::withCookies(['cart' => $cart->token])->test(CheckoutForm::class)
        ->set('name', 'Иван')->set('phone', '89001234567')->set('consent', true);
    $certificate->forceFill(['balance' => '100.00'])->save();
    $this->travel(10)->seconds();

    $component->call('submit')->assertHasErrors('form')->assertNoRedirect()
        ->assertSee(__('certificates.errors.balance_changed'));
    expect(Order::query()->count())->toBe(0);

    // The page now shows the new figures: the next submit goes through.
    $component->call('submit')->assertHasNoErrors();
    expect(Order::query()->sole()->certificate_amount)->toBe('100.00');
});

it('answers an unknown, a blocked and a foreign code the same way and pauses guessing (GC-11)', function (): void {
    // The pause is counted in whole seconds: a frozen clock keeps a slow run from reading «59 с».
    $this->freezeTime();
    $cart = cartWith(sellable(['name' => 'Товар']));
    $blocked = issueCertificate();
    $blocked->forceFill(['status' => GiftCertificateStatus::Blocked])->save();
    $component = Livewire::withCookies(['cart' => $cart->token])->test(CheckoutForm::class);

    foreach (['AAAAAAAAAAAAAAAA', certificateCode($blocked), 'short'] as $code) {
        $component->call('applyCertificate', $code)->assertSee(__('certificates.messages.not_found'));
    }

    $component->call('applyCertificate', certificateCode(issueCertificate()))->assertSee(__('certificates.messages.throttled', ['seconds' => 60]));
    expect($cart->refresh()->gift_certificate_id)->toBeNull();
});

it('gives the whole payment back once when the order is cancelled or deleted (GC-21)', function (): void {
    $certificate = issueCertificate(['amount' => 40000]);
    $admin = User::factory()->admin()->create();
    $order = placeOrder(certificateCart($certificate));
    // The switch does not matter for money going back (GC-01).
    certificatesOn(['certificates_enabled' => false]);

    $order = app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, $admin);

    expect($order->certificate_amount)->toBe('0.00')
        ->and($order->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($certificate->refresh()->balance)->toBe('400.00')
        ->and($certificate->status)->toBe(GiftCertificateStatus::Active);

    app(OrderService::class)->delete($order, $admin);
    expect($certificate->refresh()->balance)->toBe('400.00')->and($certificate->transactions()->count())->toBe(3);
});

it('gives the payment back when an unfinished order is deleted (GC-21)', function (): void {
    $certificate = issueCertificate(['amount' => 40000]);
    $order = placeOrder(certificateCart($certificate));

    app(OrderService::class)->delete($order, User::factory()->admin()->create());

    expect($certificate->refresh()->balance)->toBe('400.00')->and($order->refresh()->certificate_amount)->toBe('0.00');
});

it('asks one query for the applied certificate on the checkout page and none on the cart page (NF-151)', function (): void {
    $queries = function (string $url, $cart): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withCookie('cart', $cart->token)->get($url)->assertOk();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => preg_match('/gift_certificate(?!_id)/', $sql) === 1)->count();
    };
    $cart = cartWith(sellable(['name' => 'Товар']));

    expect($queries('/checkout', $cart))->toBe(0);

    $cart->forceFill(['gift_certificate_id' => issueCertificate(['amount' => 40000])->id])->save();

    expect($queries('/checkout', $cart))->toBe(1)->and($queries('/cart', $cart))->toBe(0);
});
