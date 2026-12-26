<?php

declare(strict_types=1);

use App\Enums\CertificateOperation;
use App\Enums\DiscountRuleType;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\SalesMode;
use App\Exceptions\CertificateException;
use App\Jobs\SendCertificateReminder;
use App\Jobs\SendGiftCertificate;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\GiftCertificateMail;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificatePayments;
use App\Services\Certificates\CertificateService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/promo.php';
require_once __DIR__.'/../../Support/discounts.php';
require_once __DIR__.'/../../Support/customers.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';

/**
 * The findings of the review of part 1b (R2…R8).
 */
beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
});

function reviewCart(int $kopecks, array $product = [], ?string $code = null)
{
    $certificate = issueCertificate(['amount' => $kopecks]);
    $cart = promoCart(sellable($product), 1, $code);
    $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();

    return [$cart, $certificate];
}

it('pays paid delivery too and leaves the rest on the certificate (GC-12)', function (): void {
    [$cart, $certificate] = reviewCart(500000);

    $order = app(OrderService::class)->createFromCart($cart, checkoutData('kurerskaia-dostavka'));
    $total = Money::fromRubles($order->total);

    expect(Money::fromRubles($order->delivery_price))->toBeGreaterThan(0)
        ->and($total)->toBe(100000 + Money::fromRubles($order->delivery_price))
        ->and(Money::fromRubles($order->certificate_amount))->toBe($total)
        ->and($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Money::fromRubles($certificate->refresh()->balance))->toBe(500000 - $total);
});

it('debits what is left after a promo code and an automatic discount (GC-13)', function (): void {
    PromoCode::factory()->percent(10)->create(['code' => 'SPRING10']);
    [$cart] = reviewCart(500000, [], 'SPRING10');
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    expect($order->total)->toBe('900.00')->and($order->certificate_amount)->toBe('900.00');

    discountsOn();
    discountRule(['value' => '20.00', 'type' => DiscountRuleType::Percent]);
    [$cart] = reviewCart(500000);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    expect(Money::fromRubles($order->auto_discount))->toBeGreaterThan(0)
        ->and($order->certificate_amount)->toBe($order->total);
});

it('pays only the order part of a mixed cart, after the reservation is stored (GC-13, NF-152)', function (): void {
    [$cart, $certificate] = reviewCart(500000);
    $reserved = sellable(['name' => 'Под резерв', 'sales_mode' => SalesMode::Reservation]);
    CartItem::factory()->forProduct($reserved)->create(['cart_id' => $cart->id]);
    sales(['reservation_via_cart' => true]);
    DB::enableQueryLog();

    $result = app(OrderService::class)->checkoutFromCart($cart, checkoutData());

    $queries = collect(DB::getQueryLog())->pluck('query');
    $debit = $queries->search(fn (string $sql): bool => str_contains($sql, 'gift_certificate_transactions'));
    $sequence = $queries->keys()->filter(fn (int $i): bool => str_contains($queries[$i], 'order_sequences'))->max();

    expect($result->order->certificate_amount)->toBe('1000.00')
        ->and($result->reservation->type)->toBe(OrderType::Reservation)
        ->and($result->reservation->certificate_amount)->toBe('0.00')
        ->and($result->reservation->gift_certificate_id)->toBeNull()
        ->and($certificate->refresh()->balance)->toBe('4000.00')
        ->and($debit)->toBeGreaterThan($sequence);
});

it('debits nothing unseen when certificates were switched on after the page was shown (R2, GC-14)', function (): void {
    [$cart, $certificate] = reviewCart(500000);
    certificatesOn(['certificates_enabled' => false]);
    $component = Livewire::withCookies(['cart' => $cart->token])->test(CheckoutForm::class)
        ->assertDontSee(__('certificates.checkout.title'))
        ->set('name', 'Иван')->set('phone', '89001234567')->set('consent', true);
    certificatesOn();
    app()->forgetScopedInstances();
    $this->travel(10)->seconds();

    $component->call('submit')->assertHasErrors('form')->assertNoRedirect();

    expect(Order::query()->count())->toBe(0)->and($certificate->refresh()->balance)->toBe('5000.00');
});

it('allows the debit only on the order the code was typed for, for a quarter of an hour (R3, GC-18)', function (): void {
    $this->actingAs($this->admin);
    $certificate = issueCertificate(['amount' => 500000]);
    $first = paidOrder('1000.00');
    $second = paidOrder('1000.00');
    $payments = app(CertificatePayments::class);
    $payments->lookup($this->admin, $first, certificateCode($certificate), '10.0.0.1');

    $redeem = fn (Order $order) => $payments->redeemByStaff($order->id, (int) $order->version, $certificate->id, 100000, $this->admin);

    expect(fn () => $redeem($second))->toThrow(CertificateException::class, __('certificates.messages.not_found'));
    $this->travel(16)->minutes();
    expect(fn () => $redeem($first))->toThrow(CertificateException::class, __('certificates.messages.not_found'));

    $payments->lookup($this->admin, $first, certificateCode($certificate), '10.0.0.1');
    expect($redeem($first)->certificate_amount)->toBe('1000.00');
});

it('does not call an order «Возврат» when no return put money on the certificate (R4)', function (): void {
    $this->actingAs($this->admin);
    returnsOn();
    $certificate = issueCertificate();
    $order = soldOrder([[sellable(), 1, '1000.00']]);
    // Paid with the certificate once, taken off again: nothing was paid at all when the goods came back.
    $order->forceFill(['gift_certificate_id' => $certificate->id, 'certificate_amount' => '0.00'])->save();

    postReturn(draftReturn($order, [0 => 1]));

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

it('asks nothing about certificates on the cabinet page once the flag is cached, and follows the binding (R5, GC-35)', function (): void {
    $owner = Customer::factory()->create();
    issueCertificate();
    signInCustomer($this, $owner);
    $this->get(route('account'))->assertOk()->assertDontSee(route('customer.certificates'));
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('account'))->assertOk();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'gift_certificate'))->count();
    };

    expect($queries())->toBe(0);

    // Bound now: the cached «no» is forgotten.
    issueCertificate(['customerId' => $owner->id]);
    $this->get(route('account'))->assertOk()->assertSee(route('customer.certificates'));
    expect($queries())->toBe(0);
});

it('reminds once a day even with an emptied cache, and not after the term moved away (R6, GC-25)', function (): void {
    Queue::fake();
    $soon = issueCertificate(['recipientEmail' => 'soon@example.test', 'expiresAt' => now()->addDays(5)]);
    $this->travelTo(now()->setTime(11, 0));

    $this->artisan('shop:loyalty')->assertSuccessful();
    Cache::flush();
    issueCertificate(['recipientEmail' => 'next@example.test', 'expiresAt' => now()->addDays(5)]);
    $this->artisan('shop:loyalty')->assertSuccessful();

    Queue::assertPushed(SendCertificateReminder::class, 1);
    expect(app(LoyaltySettings::class)->refresh()->certificates_reminded_on)->toBe(now()->toDateString());

    Mail::fake();
    GiftCertificate::query()->whereKey($soon->id)->update(['expires_at' => now()->addYear()]);
    app()->call([new SendCertificateReminder($soon->id), 'handle']);
    Mail::assertNothingSent();
});

it('finds an order whose certificate amount disagrees with the journal, an undone return included (R7, NF-152)', function (): void {
    $this->actingAs($this->admin);
    [$cart, $certificate] = reviewCart(500000);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    $audit = app(CertificateAudit::class);
    $ledger = app(CertificateLedger::class);
    // A return and its undoing: a `refund` row and a `redeem` row, the amount back where it was.
    $ledger->post($certificate->id, CertificateOperation::Refund, 30000, ['order_id' => $order->id]);
    $ledger->redeem($certificate->id, 30000, $order->id);

    expect($audit->allOrders())->toBe([]);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();

    Order::query()->whereKey($order->id)->update(['certificate_amount' => '999.00']);

    expect($audit->brokenOrders([$order->id]))->toBe([$order->number]);
    $this->artisan('shop:loyalty', ['--audit' => true])->expectsOutputToContain($order->number)->assertFailed();
});

it('brings the payment method back when money becomes due again (R11, GC-13)', function (): void {
    $this->actingAs($this->admin);
    $certificate = issueCertificate(['amount' => 100000]);
    $cart = promoCart(sellable());
    $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    $method = 'Наличными при получении';

    expect($order->payment_method)->toBe(__('certificates.payment_method'));

    $edit = function (int $qty) use ($order): Order {
        $fresh = $order->refresh()->load('items');
        $data = EditData::fromOrder($fresh)->with(['items' => [EditItem::fromItem($fresh->items->first(), $qty)]]);

        return app(OrderEditor::class)->apply($fresh->id, (int) $fresh->version, $data, $this->admin)->order;
    };

    $raised = $edit(3);
    expect($raised->payment_method)->toBe(__('certificates.payment_method_with', ['method' => $raised->certificate_payment_method]))
        ->and($raised->certificate_payment_method)->not->toBe('')
        ->and($edit(1)->payment_method)->toBe(__('certificates.payment_method'));

    // Taken off altogether: the method as it was.
    $edit(2);
    $fresh = $order->refresh();
    app(CertificatePayments::class)->detachByStaff($fresh->id, (int) $fresh->version, $this->admin);

    expect($order->refresh()->payment_method)->toBe($order->certificate_payment_method)->toBe($method);
});

it('writes the letter to the address «Отправить» recorded (R11, GC-31)', function (): void {
    Queue::fake();
    $certificate = issueCertificate(['recipientEmail' => 'first@example.test']);
    app(CertificateService::class)->send($this->admin, $certificate);
    GiftCertificate::query()->whereKey($certificate->id)->update(['recipient_email' => 'second@example.test']);

    Mail::fake();
    app()->call([new SendGiftCertificate($certificate->id), 'handle']);

    Mail::assertSent(GiftCertificateMail::class, fn ($mail): bool => $mail->hasTo('first@example.test') && ! $mail->hasTo('second@example.test'));
});
