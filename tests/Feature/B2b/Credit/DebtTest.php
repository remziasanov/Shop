<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\CreditAccount;
use App\Models\Order;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;

require_once __DIR__.'/../../../Support/returns.php';

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
});

/** The debt of the account is what the «Оплата» blocks of its orders say (CR-03). */
function assertDebtMatches(CreditAccount $account): int
{
    $expected = Order::query()->where('credit_account_id', $account->id)->where('status', '!=', OrderStatus::Cancelled->value)->get()
        ->sum(fn (Order $order): int => PaymentSummary::of($order)->remaining());

    expect(creditFigures($account)->debt)->toBe($expected);

    return $expected;
}

it('counts the debt as «к оплате» through payments, refunds, returns, a certificate, edits and cancellation', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '100000.00');
    $product = sellable(['base_price' => '1000.10', 'stock_qty' => 100]);
    $first = placeOnCredit($customer, $product, 3);
    $second = placeOnCredit($customer, sellable(['base_price' => '500.00']), 2);
    expect(assertDebtMatches($account))->toBe(400030);

    pay($first, 1000);
    expect(assertDebtMatches($account))->toBe(300030);

    // An overpaid order never lowers the debt of another.
    pay($second, 1500, overpay: true);
    expect(assertDebtMatches($account))->toBe(200030);

    refundOf($second, 1000);
    expect(assertDebtMatches($account))->toBe(250030);

    saveEdit($second, withQty($second, $second->items()->first()->product, 1));
    expect(assertDebtMatches($account))->toBe(200030);

    returnsOn();
    app(OrderService::class)->changeStatus($first->refresh(), OrderStatus::Confirmed, editAdmin());
    app(OrderService::class)->changeStatus($first->refresh(), OrderStatus::Ready, editAdmin());
    app(OrderService::class)->changeStatus($first->refresh(), OrderStatus::Completed, editAdmin());
    returned($first->refresh(), [1]);
    expect(assertDebtMatches($account))->toBe(100020);

    // A certificate covers a part.
    $first->refresh()->forceFill(['certificate_amount' => '100.20'])->save();
    expect(assertDebtMatches($account))->toBe(90000);

    app(OrderService::class)->changeStatus($second->refresh(), OrderStatus::Cancelled, editAdmin());
    expect(assertDebtMatches($account))->toBe(90000);

    $third = placeOnCredit($customer, sellable(['base_price' => '10.00']));
    expect(assertDebtMatches($account))->toBe(91000);
    app(OrderService::class)->delete($third, editAdmin());
    expect(creditFigures($account)->debt)->toBe(90000);
});

it('counts overdue debt only after the due date (CR-05)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer);
    $order = placeOnCredit($customer, sellable(['base_price' => '1000.00']));
    $order->forceFill(['payment_due_at' => '2027-03-01'])->save();
    expect(creditFigures($account)->overdue)->toBe(0);

    $this->travelTo('2027-03-02 00:30:00');
    expect(creditFigures($account)->overdue)->toBe(100000)->and(creditFigures($account)->available(1_000_000))->toBe(900000);

    pay($order, 1000);
    expect(creditFigures($account)->overdue)->toBe(0)->and(creditFigures($account)->debt)->toBe(0);
});
