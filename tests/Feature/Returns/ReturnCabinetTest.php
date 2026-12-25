<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Order;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;

require_once __DIR__.'/../../Support/customers.php';
require_once __DIR__.'/../../Support/payments.php';

function returnCabinetOrder(Customer $customer): Order
{
    $order = soldOrder([[sellable(['name' => 'Кружка']), 3, '100.00']]);
    $order->forceFill(['customer_id' => $customer->id])->save();

    return $order;
}

it('shows nothing while the cabinet setting is off (RT-20)', function (): void {
    returnsOn();
    $customer = makeCustomer();
    $order = returnCabinetOrder($customer);
    returned($order, [0 => 1]);

    signInCustomer($this, $customer);
    $this->get(route('customer.orders'))->assertOk()->assertDontSee('data-order-return-badge', false);
    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertDontSee('data-order-returns', false);
});

it('shows posted returns without the reason or the author, the money only with PS-08 (RT-20)', function (): void {
    returnsOn(['returns_show_in_cabinet' => true]);
    payments(['payment_show_to_customer' => false]);
    $customer = makeCustomer();
    $order = returnCabinetOrder($customer);
    pay($order, 300, $admin = returnAdmin());
    $posted = returned($order, [0 => 1], ['reason' => 'other', 'reason_comment' => 'Секрет'], $admin);
    $draft = draftReturn($order->refresh(), [0 => 1], user: $admin);
    $cancelled = returned($order, [0 => 1], user: $admin);
    app(ReturnService::class)->cancel($cancelled->id, 'x', $cancelled->version, $admin);
    app(ReturnService::class)->markRefunded($posted->id, $posted->version, new RefundMark, $admin);

    signInCustomer($this, $customer);
    $this->get(route('customer.orders'))->assertOk()->assertSee('data-order-return-badge', false);
    $page = $this->get(route('customer.orders.show', $order->uuid))->assertOk();
    $page->assertSee($posted->number)->assertSee('Кружка')
        ->assertDontSee($draft->number)->assertDontSee($cancelled->number)->assertDontSee('Секрет')->assertDontSee($admin->name)
        ->assertDontSee(__('returns.cabinet.refunded'));

    payments(['payment_show_to_customer' => true]);
    $this->get(route('customer.orders.show', $order->uuid))->assertSee(__('returns.cabinet.refunded'));

    nextRequest();
    signInCustomer($this, makeCustomer(['email' => 'other@example.com']));
    $this->get(route('customer.orders.show', $order->uuid))->assertNotFound();
});

it('adds the returned column to the history file only while buyers see returns (RT-20)', function (bool $show): void {
    returnsOn(['returns_show_in_cabinet' => $show]);
    $customer = Customer::factory()->create();
    returned(returnCabinetOrder($customer), [0 => 1]);
    $path = sys_get_temp_dir().'/'.uniqid('h-', true).'.xlsx';

    app(CustomerOrdersExporter::class)->writeXlsx($customer, ['from' => '', 'until' => '', 'types' => [], 'statuses' => [], 'with_items' => false], $path);
    $header = returnsXlsx($path)[__('customer_export.xlsx.orders_sheet')][0];
    @unlink($path);

    expect(in_array(__('customer_export.xlsx.orders.returned'), $header, true))->toBe($show);
})->with([true, false]);
