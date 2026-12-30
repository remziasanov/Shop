<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\Certificates\CertificatePayments;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentData;
use App\Services\Orders\PaymentSummary;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../../../Support/returns.php';
require_once __DIR__.'/../../../Support/certificates.php';

/*
 * CR-08: money operations on a placed deferred order keep the limit, as the order editor does.
 */

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
    $this->customer = makeCustomer();
    $this->account = creditAccount($this->customer, '1000.00');
    $this->order = placeOnCredit($this->customer, sellable(['base_price' => '600.00']));
    // Paid, and the limit is then used up by another order.
    pay($this->order, 600);
    placeOnCredit($this->customer, sellable(['base_price' => '900.00']));
    $this->payer = staffWith(['orders.view', 'orders.payment', 'orders.update']);
});

function operationsOn(Order $order): int
{
    return $order->payments()->count();
}

it('refuses a refund and a cancelled payment that raise the debt above the limit (CR-08)', function (): void {
    expect(fn () => refundOf($this->order, 600, $this->payer))->toThrow(SalesException::class, __('b2b.credit.errors.over_forbidden'));
    expect(fn () => voidOf($this->order, $this->order->payments()->sole(), actor: $this->payer))->toThrow(SalesException::class, __('b2b.credit.errors.over_forbidden'));

    expect(operationsOn($this->order))->toBe(1)->and($this->order->payments()->sole()->voided_at)->toBeNull()
        ->and($this->order->refresh()->paid_amount)->toBe('600.00')->and(creditFigures($this->account)->debt)->toBe(90000);

    // What still fits the limit goes through without any right.
    refundOf($this->order, 100, $this->payer);
    expect(creditFigures($this->account)->debt)->toBe(100000);
});

it('lets them through with credit.override and a reason, journalled (CR-08)', function (): void {
    $allowed = staffWith(['orders.view', 'orders.payment', 'orders.update', 'credit.override']);
    $data = fn (?string $reason): PaymentData => new PaymentData(60000, comment: 'Возврат', creditReason: $reason);

    expect(fn () => ledger()->refund($this->order->id, (int) $this->order->refresh()->version, $data(null), $allowed))
        ->toThrow(SalesException::class, __('b2b.credit.errors.over_reason'));

    ledger()->refund($this->order->id, (int) $this->order->refresh()->version, $data('Договорились'), $allowed);

    expect(creditFigures($this->account)->debt)->toBe(150000)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CreditLimitOverridden->value)->sole()->data['reason'])->toBe('Договорились');
});

it('offers the reason in the order card only to the right (CR-08)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ViewOrder::class, ['record' => $this->order->getRouteKey()])
        ->callAction('refund', ['amount' => '600', 'comment' => 'Возврат', 'credit_reason' => 'Согласовано', 'paid_at' => now()->format('Y-m-d H:i')])
        ->assertHasNoActionErrors();

    expect(creditFigures($this->account)->debt)->toBe(150000);
});

it('checks a cancelled order for nothing: it is no debt (CR-03)', function (): void {
    $this->order->forceFill(['status' => OrderStatus::Cancelled])->save();

    refundOf($this->order, 600, $this->payer);

    expect(creditFigures($this->account)->debt)->toBe(90000);
});

it('refuses to unlink a certificate that would raise the debt above the limit (CR-08)', function (): void {
    certificatesOn();
    $admin = User::factory()->admin()->create();
    $customer = makeCustomer(['email' => 'second@example.com']);
    $account = creditAccount($customer, '500.00');
    $order = placeOnCredit($customer, sellable(['base_price' => '400.00']));
    $certificate = issueCertificate(['amount' => 30000], $admin);
    $payments = app(CertificatePayments::class);
    $quote = $payments->lookup($admin, $order->refresh(), certificateCode($certificate), '127.0.0.1');
    $payments->redeemByStaff($order->id, (int) $order->version, $quote->certificate->id, $quote->amount, $admin);
    placeOnCredit($customer, sellable(['base_price' => '300.00']));
    $seller = staffWith(['orders.view', 'orders.update', 'gift_certificates.redeem']);

    expect(fn () => $payments->detachByStaff($order->id, (int) $order->refresh()->version, $seller))->toThrow(SalesException::class);
    expect($order->refresh()->certificate_amount)->toBe('300.00')->and($certificate->refresh()->balance)->toBe('0.00');

    $payments->detachByStaff($order->id, (int) $order->version, $admin, 'Договорились');

    expect($order->refresh()->certificate_amount)->toBe('0.00')->and(PaymentSummary::of($order)->remaining())->toBe(40000)
        ->and(creditFigures($account)->debt)->toBe(70000);
});

it('names the method with the days of the locked account, also next to a certificate (CR-05)', function (): void {
    certificatesOn();
    $customer = makeCustomer(['email' => 'third@example.com']);
    creditAccount($customer, '1000.00', 14);
    $cart = companyCart($customer, sellable(['base_price' => '400.00']));
    $cart->forceFill(['gift_certificate_id' => issueCertificate(['amount' => 10000])->id])->save();
    $changed = false;
    // The term is changed right after the terms were read without a lock.
    DB::listen(function ($query) use (&$changed, $customer): void {
        if (! $changed && str_contains($query->sql, 'credit_accounts') && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'is_active')) {
            $changed = true;
            DB::table('credit_accounts')->where('customer_id', $customer->id)->update(['term_days' => 30]);
        }
    });

    $data = new CheckoutData(...array_merge(get_object_vars(creditCheckoutData()), ['shownCertificate' => 10000]));
    $order = app(OrderService::class)->createFromCart($cart, $data);

    expect($changed)->toBeTrue()->and($order->credit_term_days)->toBe(30)
        ->and($order->payment_method)->toContain('30 дней')->not->toContain('14 дней');
});
