<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Events\OrderChangedForReports;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderTimeline;
use App\Services\Orders\PaymentData;
use App\Services\Orders\PaymentSummary;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    payments();
});

it('computes the status from the journal: partial, paid, overpaid, refunded, unpaid again (PS-02, PS-03)', function (): void {
    $order = paidOrder('1000.00');
    expect($order->payment_status)->toBe(PaymentStatus::Unpaid)->and($order->paid_amount)->toBe('0.00');

    $first = pay($order, 400);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Partial)
        ->and($order->paid_amount)->toBe('400.00')->and($order->paid_at)->toBeNull()
        ->and(PaymentSummary::of($order)->remaining())->toBe(60_000);

    $second = pay($order, 600);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)->and($order->paid_at)->not->toBeNull();

    $third = pay($order, 100, overpay: true);
    expect($order->refresh()->paid_amount)->toBe('1100.00')->and(PaymentSummary::of($order)->overpaid())->toBe(10_000);

    $refund = refundOf($order, 1100);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Refunded)->and($order->paid_amount)->toBe('0.00')->and($order->paid_at)->toBeNull();

    voidOf($order, $refund);
    voidOf($order, $third);
    voidOf($order, $second);
    voidOf($order, $first);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and(OrderPayment::query()->whereNotNull('voided_at')->count())->toBe(4)
        ->and(OrderPayment::query()->count())->toBe(4);
});

it('refuses to void a payment while the refunds would exceed the payments, then allows it (PS-04)', function (): void {
    $order = paidOrder('1000.00');
    $payment = pay($order, 1000);
    $refund = refundOf($order, 1000);

    expect(fn () => voidOf($order, $payment))->toThrow(SalesException::class, __('payments.errors.void_refund_first'));
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Refunded)->and($payment->refresh()->voided_at)->toBeNull();

    voidOf($order, $refund);
    voidOf($order, $payment);

    expect($order->refresh()->paid_amount)->toBe('0.00')->and($order->payment_status)->toBe(PaymentStatus::Unpaid);
});

it('checks the amount, the date, the refund comment and the void reason (PS-04)', function (): void {
    $order = paidOrder('1000.00');
    $admin = editAdmin();
    $version = fn (): int => (int) $order->refresh()->version;
    $data = fn (int $amount, array $extra = []): PaymentData => new PaymentData($amount, ...$extra);

    expect(fn () => ledger()->recordPayment($order->id, $version(), $data(0), $admin))->toThrow(SalesException::class)
        ->and(fn () => ledger()->recordPayment($order->id, $version(), $data(100_001), $admin))->toThrow(SalesException::class)
        ->and(fn () => ledger()->recordPayment($order->id, $version(), $data(100, ['paidAt' => now()->addHour()]), $admin))->toThrow(SalesException::class, __('payments.errors.date_future'))
        ->and(fn () => ledger()->recordPayment($order->id, $version(), $data(100, ['paidAt' => $order->created_at->copy()->subHour()]), $admin))->toThrow(SalesException::class, __('payments.errors.date_before_order'))
        ->and(fn () => refundOf($order, 1))->toThrow(SalesException::class);

    $payment = pay($order, 500);

    expect(fn () => refundOf($order, 501))->toThrow(SalesException::class)
        ->and(fn () => refundOf($order, 100, comment: '  '))->toThrow(SalesException::class, __('payments.errors.comment_required'))
        ->and(fn () => voidOf($order, $payment, ' '))->toThrow(SalesException::class, __('payments.errors.reason_required'));

    voidOf($order, $payment);
    expect(fn () => voidOf($order, $payment))->toThrow(SalesException::class, __('payments.errors.operation_missing'));

    ledger()->markPaid($order->id, $version(), $admin);
    expect(fn () => ledger()->markPaid($order->id, $version(), $admin))->toThrow(SalesException::class, __('payments.errors.already_paid'));
});

it('refuses a stale version, moves the version and keeps status and stock (PS-04, PS-05)', function (): void {
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 5]);
    $order = editableOrder([[$product, 1]]);
    $version = (int) $order->version;

    pay($order, 100);

    expect((int) $order->refresh()->version)->toBe($version + 1)
        ->and($order->status)->toBe(OrderStatus::New)
        ->and($product->refresh()->stock_qty)->toBe(4)
        ->and(fn () => ledger()->recordPayment($order->id, $version, new PaymentData(100), editAdmin()))->toThrow(ConcurrentEditException::class)
        ->and(OrderPayment::query()->count())->toBe(1);
});

it('allows only a refund and a void on a cancelled request (PS-05)', function (): void {
    $order = paidOrder('1000.00');
    $payment = pay($order, 500);
    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, editAdmin());

    expect(fn () => pay($order, 100))->toThrow(SalesException::class, __('payments.errors.closed_status'))
        ->and(fn () => ledger()->markPaid($order->id, (int) $order->refresh()->version, editAdmin()))->toThrow(SalesException::class);

    $refund = refundOf($order, 100);
    voidOf($order, $refund);
    voidOf($order, $payment);

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});

it('has no mark for inquiries, refuses a zero total and a deleted request (PS-01, PS-03, PS-05)', function (): void {
    $inquiry = Order::factory()->inquiry()->create();
    $free = Order::factory()->order()->create(['total' => '0.00', 'items_total' => '0.00']);
    $gone = paidOrder();
    app(OrderService::class)->delete($gone, editAdmin());

    expect(fn () => ledger()->recordPayment($inquiry->id, (int) $inquiry->refresh()->version, new PaymentData(100), editAdmin()))->toThrow(SalesException::class, __('payments.errors.not_for_inquiry'))
        ->and(fn () => ledger()->recordPayment($free->id, (int) $free->refresh()->version, new PaymentData(100), editAdmin()))->toThrow(SalesException::class, __('payments.errors.not_required'))
        ->and(PaymentSummary::of($free)->notRequired())->toBeTrue()
        ->and(fn () => ledger()->recordPayment($gone->id, (int) $gone->version, new PaymentData(100), editAdmin()))->toThrow(SalesException::class);
});

it('refuses staff without orders.payment and everyone while the switch is off (PS-01)', function (): void {
    $order = paidOrder();
    $version = (int) $order->version;

    expect(fn () => ledger()->markPaid($order->id, $version, staffWith(['orders.view', 'orders.update'])))->toThrow(AuthorizationException::class)
        ->and(fn () => ledger()->markPaid($order->id, $version, staffWith(['orders.payment'])))->toThrow(AuthorizationException::class);

    payments(['payments_enabled' => false]);

    expect(fn () => ledger()->markPaid($order->id, $version, editAdmin()))->toThrow(AuthorizationException::class)
        ->and(OrderPayment::query()->count())->toBe(0);
});

it('moves the status both ways when the editor changes the total (PS-03)', function (): void {
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 10]);
    $order = editableOrder([[$product, 1]]);
    pay($order, 1000);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);

    saveEdit($order, withQty($order, $product, 2));
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Partial)->and($order->paid_at)->toBeNull()
        ->and(PaymentSummary::of($order)->remaining())->toBe(100_000);

    saveEdit($order, withQty($order, $product, 1));
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)->and($order->paid_at)->not->toBeNull();

    // The status stays true while the switch is off.
    payments(['payments_enabled' => false]);
    saveEdit($order, withQty($order, $product, 2));
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Partial);
});

it('writes the admin journal without personal data, the timeline and announces the change to the reports (PS-04, RB-12, NF-85)', function (): void {
    Event::fake([OrderChangedForReports::class]);
    $order = paidOrder('1000.00', ['customer_name' => 'Иван Секретов']);
    $admin = editAdmin();

    $payment = ledger()->recordPayment($order->id, (int) $order->version, new PaymentData(30_000, method: 'Перевод Иванову', comment: 'Секретный комментарий'), $admin);
    voidOf($order, $payment, 'Личная причина', $admin);

    $entries = AdminAuditEntry::query()->whereIn('action', [AuditAction::OrderPaymentRecorded->value, AuditAction::OrderPaymentVoided->value])->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->data)->toEqual(['number' => $order->number, 'amount' => '300.00'])
        ->and($entries[0]->source)->toBe(StatusChangeSource::Admin)
        ->and(json_encode($entries->pluck('data'), JSON_UNESCAPED_UNICODE))->not->toContain('Секрет')->not->toContain('Иван');

    $titles = collect(app(OrderTimeline::class)->for($order->refresh()))->flatMap(fn (array $entry): array => array_column($entry['rows'], 'title'));
    expect($titles)->toContain('Оплата', 'Отменена запись об оплате', 'Причина отмены записи')
        ->and(OrderChange::query()->where('order_id', $order->id)->count())->toBe(3);

    Event::assertDispatched(OrderChangedForReports::class, 2);
});

it('records «Оплата получена» of a manual order in the same transaction (DO-06)', function (): void {
    manualOrders();
    $product = sellable(['base_price' => '1000.00']);
    $data = manualData([manualItem($product, 2)], ['paymentReceived' => true, 'paymentMethod' => 'nalicnymi-pri-polucenii']);

    $order = createManual($data);

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->paid_amount)->toBe('2000.00')
        ->and($order->payments)->toHaveCount(1)
        ->and($order->payments[0]->method)->toBe($order->payment_method);

    $part = createManual(manualData([manualItem($product, 1)], ['paymentReceived' => true, 'paymentAmount' => 40_000]));
    expect($part->refresh()->payment_status)->toBe(PaymentStatus::Partial)->and($part->paid_amount)->toBe('400.00');
});

it('creates no manual order when the received amount or the right is wrong (DO-06)', function (): void {
    manualOrders();
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 5]);

    expect(fn () => createManual(manualData([manualItem($product)], ['paymentReceived' => true, 'paymentAmount' => 200_000])))->toThrow(SalesException::class)
        ->and(fn () => createManual(manualData([manualItem($product)], ['paymentReceived' => true]), staffWith(['orders.view', 'orders.create', 'customers.view'])))->toThrow(AuthorizationException::class);

    payments(['payments_enabled' => false]);

    expect(fn () => createManual(manualData([manualItem($product)], ['paymentReceived' => true])))->toThrow(AuthorizationException::class)
        ->and(Order::query()->count())->toBe(0)
        ->and($product->refresh()->stock_qty)->toBe(5);

    expect(OrderItem::query()->count())->toBe(0);
});

it('takes nothing from the editor when nothing was ever marked (NF-84)', function (): void {
    $product = sellable(['base_price' => '1000.00']);
    $order = editableOrder([[$product, 1]]);

    app(OrderEditor::class)->apply($order->id, (int) $order->version, withQty($order, $product, 2), editAdmin());

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Unpaid);
});
