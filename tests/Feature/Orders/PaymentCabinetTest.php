<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';

use App\Models\Customer;
use App\Models\Order;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Orders\PaymentData;
use App\Support\Money;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    payments();
});

/** @return array{0: Customer, 1: Order} a customer with a partly paid order */
function cabinetOrder(): array
{
    $customer = Customer::factory()->create();
    $order = paidOrder('1000.00');
    $order->forceFill(['customer_id' => $customer->id])->save();
    ledger()->recordPayment($order->id, (int) $order->refresh()->version, new PaymentData(40_000, comment: 'Внутренний комментарий'), editAdmin());

    return [$customer, $order->refresh()];
}

it('shows nothing until «Показывать статус оплаты покупателю» is on (PS-08)', function (): void {
    [$customer, $order] = cabinetOrder();
    signInCustomer($this, $customer);

    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertDontSee('data-order-payment', false);
    $this->get(route('customer.orders'))->assertOk()->assertDontSee('data-payment-badge', false);

    payments(['payment_show_to_customer' => true]);

    $this->get(route('customer.orders.show', $order->uuid))
        ->assertSee('data-order-payment', false)
        ->assertSee('Оплачен частично')
        ->assertSee(__('payments.paid_of', ['paid' => Money::format(40_000), 'total' => Money::format(100_000)]))
        ->assertDontSee('Внутренний комментарий');
    $this->get(route('customer.orders'))->assertSee('data-payment-badge="partial"', false);
    $this->get(route('order.thanks', $order->uuid))->assertDontSee('data-order-payment', false);
});

it('adds «Оплата» to the history export only while the customer may see it (PS-10)', function (): void {
    [$customer] = cabinetOrder();
    $header = function () use ($customer): array {
        $path = tempnam(sys_get_temp_dir(), 'cx').'.xlsx';
        app(CustomerOrdersExporter::class)->writeXlsx($customer, ['from' => now()->subDay()->toDateString(), 'until' => now()->toDateString(), 'types' => [], 'statuses' => [], 'with_items' => false], $path);
        $reader = new Reader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();
        unlink($path);

        return $rows;
    };

    expect($header()[0])->not->toContain('Оплата', 'Трек-номер');

    payments(['payment_show_to_customer' => true]);
    $rows = $header();
    expect($rows[0])->toContain('Оплата')->and($rows[1])->toContain('Оплачен частично');

    $pdf = app(OrderPdfRenderer::class)->history($customer, ['from' => now()->toDateString(), 'until' => now()->toDateString()], false, app(CustomerOrdersExporter::class)->chunks($customer, ['from' => now()->subDay()->toDateString(), 'until' => now()->toDateString(), 'types' => [], 'statuses' => [], 'with_items' => false], false));
    expect($pdf)->toStartWith('%PDF');
});

it('wipes payment comments and typed-in methods on anonymization and keeps the sums (NF-85)', function (): void {
    [$customer, $order] = cabinetOrder();
    ledger()->recordPayment($order->id, (int) $order->version, new PaymentData(10_000, method: 'Перевод от Иванова'), editAdmin());
    ledger()->recordPayment($order->id, (int) $order->refresh()->version, new PaymentData(10_000, method: 'Наличными при получении'), editAdmin());
    voidOf($order, $order->payments()->firstOrFail(), 'Ошибся Иванов');

    app(CustomerAnonymizer::class)->anonymize($customer);

    $order->refresh()->load('payments', 'editLog');
    expect($order->payments->pluck('comment')->filter())->toBeEmpty()
        ->and($order->payments->pluck('method')->all())->toContain('Другое', 'Наличными при получении')->not->toContain('Перевод от Иванова')
        ->and($order->editLog->where('field', 'payment_void_reason')->pluck('new_value')->filter())->toBeEmpty()
        ->and($order->paid_amount)->toBe('200.00');
});
