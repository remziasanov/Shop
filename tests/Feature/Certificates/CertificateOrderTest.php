<?php

declare(strict_types=1);

use App\Enums\CertificateOperation;
use App\Enums\CertificateRefundMode;
use App\Enums\GiftCertificateStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\CertificateException;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\ReturnException;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateGrants;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificatePayments;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\PaymentData;
use App\Services\Orders\PaymentLedger;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';

beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/** The staff lookup and debit of a certificate, as the two steps of the page do it. */
function redeemOn(Order $order, $certificate, User $actor): Order
{
    $payments = app(CertificatePayments::class);
    $quote = $payments->lookup($actor, $order->refresh(), certificateCode($certificate), '127.0.0.1');

    return $payments->redeemByStaff($order->id, (int) $order->version, $quote->certificate->id, $quote->amount, $actor);
}

it('lets a manager take a certificate on an order and return it (GC-18)', function (): void {
    $manager = User::factory()->manager()->create();
    $order = paidOrder('2500.00');
    $certificate = issueCertificate(['amount' => 180000]);

    $order = redeemOn($order, $certificate, $manager);

    expect($order->certificate_amount)->toBe('1800.00')->and($order->payment_status)->toBe(PaymentStatus::Partial)
        ->and($certificate->refresh()->balance)->toBe('0.00')
        ->and($order->editLog()->where('field', 'certificate')->value('new_value'))->toContain($certificate->maskedCode())
        ->and(AdminAuditEntry::query()->where('action', 'certificate.redeemed_by_staff')->count())->toBe(1);

    $order = app(CertificatePayments::class)->detachByStaff($order->id, (int) $order->version, $manager);

    expect($order->certificate_amount)->toBe('0.00')->and($order->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($certificate->refresh()->balance)->toBe('1800.00')
        ->and(AdminAuditEntry::query()->where('action', 'certificate.detached_by_staff')->count())->toBe(1);
});

it('takes only what money still owes and refuses a second certificate (GC-18)', function (): void {
    payments();
    $order = paidOrder('1000.00');
    pay($order, 300);
    $first = issueCertificate(['amount' => 500000]);

    $order = redeemOn($order, $first, $this->admin);

    expect($order->certificate_amount)->toBe('700.00')->and($order->payment_status)->toBe(PaymentStatus::Paid);
    expect(fn () => redeemOn($order, issueCertificate(), $this->admin))->toThrow(CertificateException::class, __('certificates.errors.other_certificate'));
    expect(fn () => redeemOn($order, $first->refresh(), $this->admin))->toThrow(CertificateException::class);
});

it('refuses a debit without the typed code, the right, the status or the version (GC-18)', function (): void {
    $order = paidOrder('1000.00');
    $certificate = issueCertificate(['amount' => 50000]);
    $payments = app(CertificatePayments::class);

    // A forged id without the grant of a code lookup.
    expect(fn () => $payments->redeemByStaff($order->id, (int) $order->version, $certificate->id, 50000, $this->admin))
        ->toThrow(CertificateException::class, __('certificates.messages.not_found'));

    $plain = User::factory()->manager()->create();
    DB::table('role_permissions')->where('permission', 'gift_certificates.redeem')->delete();
    app()->forgetInstance(PermissionService::class);
    expect(fn () => app(CertificatePayments::class)->lookup($plain, $order, certificateCode($certificate), '127.0.0.1'))->toThrow(AuthorizationException::class);

    app(CertificateGrants::class)->put($certificate->id, CertificateGrants::REDEEM, $this->admin->id);
    expect(fn () => $payments->redeemByStaff($order->id, (int) $order->version + 1, $certificate->id, 50000, $this->admin))->toThrow(ConcurrentEditException::class);

    $order->forceFill(['status' => OrderStatus::Completed])->save();
    expect(fn () => $payments->redeemByStaff($order->id, (int) $order->version, $certificate->id, 50000, $this->admin))->toThrow(CertificateException::class);
    expect($certificate->refresh()->balance)->toBe('500.00');
});

it('runs the two-step page without keeping the code (GC-18, NF-153)', function (): void {
    $order = paidOrder('1000.00');
    $certificate = issueCertificate(['amount' => 50000]);
    $code = certificateCode($certificate);

    $this->get(route('admin.certificates.redeem', $order))->assertOk();
    $preview = $this->post(route('admin.certificates.redeem.preview', $order), ['certificate_code' => $code])
        ->assertOk()->assertDontSee($code)->assertSee($certificate->maskedCode());
    expect(session()->all())->not->toContain($code)->and($preview->headers->get('Cache-Control'))->toContain('no-store');

    $this->post(route('admin.certificates.redeem.confirm', $order), ['certificate_id' => $certificate->id, 'amount' => 50000, 'version' => $order->version])
        ->assertRedirect();

    expect($order->refresh()->certificate_amount)->toBe('500.00');
});

it('pays a manual order with a certificate, the rest in money (GC-18, DO)', function (): void {
    manualOrders();
    payments();
    $certificate = issueCertificate(['amount' => 40000]);
    app(CertificateGrants::class)->put($certificate->id, CertificateGrants::REDEEM, $this->admin->id);

    $order = createManual(manualData([manualItem(sellable(['base_price' => '1000.00']))], ['certificateId' => $certificate->id, 'paymentReceived' => true]), $this->admin);

    expect($order->certificate_amount)->toBe('400.00')->and($order->paid_amount)->toBe('600.00')
        ->and($order->payment_status)->toBe(PaymentStatus::Paid)->and($certificate->refresh()->balance)->toBe('0.00');
});

it('gives the excess back when the editor lowers the total and charges more only on a tick (GC-20)', function (): void {
    $certificate = issueCertificate(['amount' => 150000]);
    $order = editableOrder([[sellable(['base_price' => '1000.00']), 2]]);
    $order = redeemOn($order, $certificate, $this->admin);
    $editor = app(OrderEditor::class);
    $save = function (int $qty, bool $topUp = false) use (&$order, $editor): Order {
        $order = $order->refresh()->load('items');
        $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items->first(), $qty)], 'redeemCertificate' => $topUp]);

        return $order = $editor->apply($order->id, (int) $order->version, $data, $this->admin)->order;
    };

    expect($save(1)->certificate_amount)->toBe('1000.00')
        ->and($certificate->refresh()->balance)->toBe('500.00')
        ->and($order->payment_status)->toBe(PaymentStatus::Paid);

    // A higher total never charges by itself.
    expect($save(3)->certificate_amount)->toBe('1000.00')->and($order->payment_status)->toBe(PaymentStatus::Partial)
        ->and($certificate->refresh()->balance)->toBe('500.00');

    expect($save(3, true)->certificate_amount)->toBe('1500.00')->and($certificate->refresh()->balance)->toBe('0.00')
        ->and($certificate->status)->toBe(GiftCertificateStatus::Used);
});

/** A completed order of two units of 1000 ₽, `$rubles` of it paid with a certificate. */
function certificateSale(string $mode, int $kopecks = 50000): array
{
    certificatesOn(['certificate_refund_mode' => CertificateRefundMode::from($mode)]);
    returnsOn();
    $certificate = issueCertificate(['amount' => 500000]);
    $order = soldOrder([[sellable(), 2, '1000.00']]);
    app(CertificateLedger::class)->redeem($certificate->id, $kopecks, $order->id);
    $order->forceFill(['gift_certificate_id' => $certificate->id, 'certificate_amount' => Money::toRubles($kopecks)])->save();

    return [$order->refresh(), $certificate->refresh()];
}

it('splits a return between the certificate and money by the setting (GC-22)', function (string $mode, string $first, string $second): void {
    [$order, $certificate] = certificateSale($mode);

    $one = postReturn(draftReturn($order, [0 => 1]));

    expect($one->certificate_refund)->toBe($first);
    expect($order->refresh()->certificate_amount)->toBe(Money::toRubles(50000 - Money::fromRubles($first)));

    $two = postReturn(draftReturn($order, [0 => 1]));

    // Returned in full: everything that the certificate paid has gone back to it.
    expect($two->certificate_refund)->toBe($second)
        ->and($order->refresh()->certificate_amount)->toBe('0.00')
        ->and($certificate->refresh()->balance)->toBe('5000.00')
        ->and($certificate->transactions()->where('kind', 'refund')->count())->toBeGreaterThan(0);
})->with([
    ['proportional', '250.00', '250.00'],
    ['certificate_first', '500.00', '0.00'],
    ['money_first', '0.00', '500.00'],
]);

it('keeps the part a staff member chose within the bounds (GC-22)', function (): void {
    [$order, $certificate] = certificateSale('proportional', 150000);
    $draft = draftReturn($order, [0 => 1]);
    $post = fn (int $part) => app(ReturnService::class)->post($draft->id, (int) $order->refresh()->version, (int) $draft->refresh()->version, $this->admin, certificatePart: $part);

    // Money cannot give back what the certificate paid: at least 500 ₽ of this 1000 ₽ go to it.
    expect(fn () => $post(49999))->toThrow(ReturnException::class);
    expect(fn () => $post(100001))->toThrow(ReturnException::class);

    expect($post(100000)->certificate_refund)->toBe('1000.00')->and($order->refresh()->certificate_amount)->toBe('500.00')
        ->and($certificate->refresh()->balance)->toBe('4500.00');
});

it('takes the part back when a return is cancelled, unless it was spent (GC-23)', function (): void {
    [$order, $certificate] = certificateSale('certificate_first');
    $service = app(ReturnService::class);
    $return = postReturn(draftReturn($order, [0 => 1]));
    app(CertificateLedger::class)->redeem($certificate->id, 490000);

    expect(fn () => $service->cancel($return->id, 'Ошибка', (int) $return->refresh()->version, $this->admin))
        ->toThrow(ReturnException::class, __('returns.errors.certificate_spent'));
    expect($order->refresh()->certificate_amount)->toBe('0.00');

    app(CertificateLedger::class)->post($certificate->id, CertificateOperation::Adjust, 100000);
    $service->cancel($return->id, 'Ошибка', (int) $return->refresh()->version, $this->admin);

    expect($order->refresh()->certificate_amount)->toBe('500.00')
        ->and($certificate->refresh()->balance)->toBe('600.00');
});

it('refuses to undo a return onto a certificate that may not be debited (GC-23)', function (Closure $break): void {
    [$order, $certificate] = certificateSale('certificate_first');
    $return = postReturn(draftReturn($order, [0 => 1]));
    $break($certificate->refresh());

    expect(fn () => app(ReturnService::class)->cancel($return->id, 'Ошибка', (int) $return->refresh()->version, $this->admin))
        ->toThrow(ReturnException::class, __('returns.errors.certificate_unusable'));
    expect($order->refresh()->certificate_amount)->toBe('0.00');
})->with([
    'blocked' => [fn ($c) => $c->forceFill(['status' => GiftCertificateStatus::Blocked])->save()],
    'expired' => [fn ($c) => $c->forceFill(['expires_at' => now()->subDay()])->save()],
    'voided' => [fn ($c) => $c->forceFill(['status' => GiftCertificateStatus::Voided])->save()],
]);

it('marks only the money part as refunded (GC-23, RT-13)', function (): void {
    payments();
    [$order] = certificateSale('proportional');
    app(PaymentLedger::class)->recordPayment($order->id, (int) $order->refresh()->version, new PaymentData(150000), $this->admin);

    $return = postReturn(draftReturn($order, [0 => 1]), refund: new RefundMark);

    expect($return->refundPayment->amount)->toBe('750.00')
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);
});

it('extends a term that ends soon or has passed when a return goes back to the certificate (GC-24)', function (int $daysLeft): void {
    certificatesOn(['certificate_restore_days' => 30]);
    [$order, $certificate] = certificateSale('certificate_first');
    $certificate->forceFill(['expires_at' => now()->addDays($daysLeft)->endOfDay(), 'status' => $daysLeft < 0 ? GiftCertificateStatus::Expired : GiftCertificateStatus::Active])->save();

    $return = postReturn(draftReturn($order, [0 => 1]));

    $certificate->refresh();
    expect($certificate->status)->toBe(GiftCertificateStatus::Active)
        ->and($certificate->balance)->toBe('5000.00')
        ->and($certificate->expires_at->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and($certificate->transactions()->where('kind', 'extend')->value('amount'))->toEqual(0)
        ->and($certificate->transactions()->where('kind', 'expire')->count())->toBe(0)
        ->and($return->certificate_refund)->toBe('500.00')
        ->and($order->refresh()->certificate_amount)->toBe('0.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->with(['ends in ten days' => [10], 'already expired' => [-3]]);

it('burns a sum returned to an expired certificate at once with no restore days, and the return stays (GC-24, GC-23)', function (): void {
    certificatesOn(['certificate_restore_days' => 0]);
    [$order, $certificate] = certificateSale('certificate_first');
    // Spent in full and past its term: the returned money has nowhere to live.
    app(CertificateLedger::class)->redeem($certificate->id, 450000);
    $certificate->refresh()->forceFill(['expires_at' => now()->subDays(3), 'status' => GiftCertificateStatus::Expired])->save();
    $draft = draftReturn($order, [0 => 1]);

    expect(app(CertificatePayments::class)->returnBurns($order->refresh()))->toBeTrue();
    $return = postReturn($draft);

    $certificate->refresh();
    expect($certificate->status)->toBe(GiftCertificateStatus::Expired)
        ->and($certificate->balance)->toBe('0.00')
        ->and($certificate->transactions()->where('kind', 'expire')->value('amount'))->toEqual(-500)
        ->and($certificate->transactions()->where('kind', 'extend')->count())->toBe(0)
        ->and($order->refresh()->certificate_amount)->toBe('0.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);

    expect(fn () => app(ReturnService::class)->cancel($return->id, 'Ошибка', (int) $return->refresh()->version, $this->admin))
        ->toThrow(ReturnException::class, __('returns.errors.certificate_unusable'));
});

it('costs at most three queries more to post a return of an order paid with a certificate (NF-151)', function (): void {
    Queue::fake();
    returnsOn();
    $count = function (bool $with): int {
        if ($with) {
            [$order] = certificateSale('proportional');
        } else {
            $order = soldOrder([[sellable(), 2, '1000.00']]);
        }

        $return = draftReturn($order, [0 => 1]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ReturnService::class)->post($return->id, (int) $order->refresh()->version, (int) $return->refresh()->version, $this->admin);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // Warms the settings caches.
    $count(false);
    $plain = $count(false);

    // The lock of the certificate, its update and the journal row.
    expect($count(true) - $plain)->toBe(3);
});
