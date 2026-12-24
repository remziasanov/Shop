<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\Export\OrdersExporter;
use App\Services\Orders\OrderQuery;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentLedger;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** @return list<list<mixed>> */
function paymentExportRows(array $params = []): array
{
    $path = tempnam(sys_get_temp_dir(), 'pay').'.xlsx';
    app(OrdersExporter::class)->export($params, $path);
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
}

it('is all off by default: no action, block, column, filter or export column (PS-01, NF-81)', function (): void {
    $settings = app(OrderDeskSettings::class);
    expect($settings->payments_enabled)->toBeFalse();
    $order = paidOrder();
    actingAs(editAdmin());

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertActionHidden('mark_paid')
        ->assertActionHidden('add_payment')
        ->assertDontSee(__('payments.fields.status'));
    Livewire::test(ListOrders::class)
        ->assertTableColumnHidden('payment_status')
        ->assertTableFilterHidden('payment_status');

    expect(paymentExportRows()[0])->not->toContain('Статус оплаты', 'Оплачено', 'Дата оплаты', 'Трек-номер');
});

it('marks, adds, refunds and voids from the card (PS-04)', function (): void {
    payments();
    $order = paidOrder('1000.00', ['payment_method' => null]);
    actingAs(editAdmin());
    $page = Livewire::test(ViewOrder::class, ['record' => $order->uuid])->assertSee(__('payments.title'));

    $page->callAction('add_payment', ['amount' => '400', 'paid_at' => now()->format('Y-m-d H:i'), 'method' => PaymentLedger::OTHER_METHOD, 'method_other' => 'Перевод на карту', 'comment' => 'Аванс'])
        ->assertHasNoActionErrors();
    expect($order->refresh()->paid_amount)->toBe('400.00')->and($order->payments[0]->method)->toBe('Перевод на карту');

    $page->callAction('mark_paid')->assertHasNoActionErrors();
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);

    $page->callAction('refund', ['amount' => '100', 'paid_at' => now()->format('Y-m-d H:i'), 'comment' => 'Брак']);
    expect($order->refresh()->paid_amount)->toBe('900.00');

    $refund = OrderPayment::query()->latest('id')->firstOrFail();
    $page->callAction('void_payment', ['operation' => $refund->id, 'reason' => 'Ошибка'])->assertHasNoActionErrors();
    expect($order->refresh()->paid_amount)->toBe('1000.00');

    $page->assertSee('Перевод на карту')->assertSee(__('payments.voided'));
});

it('refuses a payment over the remainder without the box and a stale form (PS-04)', function (): void {
    payments();
    $order = paidOrder('1000.00');
    actingAs(editAdmin());
    $page = Livewire::test(ViewOrder::class, ['record' => $order->uuid]);

    $page->callAction('add_payment', ['amount' => '1500', 'paid_at' => now()->format('Y-m-d H:i')]);
    expect(OrderPayment::query()->count())->toBe(0);

    $page->mountAction('mark_paid');
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, editAdmin());
    $page->callMountedAction();
    expect(OrderPayment::query()->count())->toBe(0);

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->callAction('add_payment', ['amount' => '1500', 'paid_at' => now()->format('Y-m-d H:i'), 'allow_overpayment' => true]);
    expect($order->refresh()->paid_amount)->toBe('1500.00');
});

it('hides the actions without orders.payment but shows the block (PS-01)', function (): void {
    payments();
    $order = paidOrder();
    actingAs(staffWith(['orders.view', 'orders.update']));

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertSee(__('payments.title'))
        ->assertActionHidden('mark_paid')
        ->assertActionHidden('add_payment');
});

it('warns about the refund when a paid request is cancelled or deleted (PS-05)', function (): void {
    payments();
    $order = paidOrder('1000.00');
    pay($order, 700);
    actingAs(editAdmin());
    $warning = __('payments.warning', ['amount' => Money::format(70_000)]);

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->mountAction('change_status')
        ->fillForm(['status' => OrderStatus::Cancelled->value])
        ->assertMountedActionModalSee($warning);
    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->mountAction('delete')
        ->assertMountedActionModalSee($warning);
    Livewire::test(ListOrders::class)
        ->mountTableBulkAction('delete', [$order->id])
        ->assertMountedActionModalSee(__('payments.warning_bulk', ['amount' => Money::format(70_000)]));
});

it('has the column, the multiple filter and the export columns only while on (PS-06, PS-10)', function (): void {
    payments();
    $unpaid = paidOrder('1000.00', ['customer_name' => 'Без оплаты']);
    $part = paidOrder('1000.00', ['customer_name' => 'Частично']);
    $full = paidOrder('1000.00', ['customer_name' => 'Полностью']);
    $inquiry = Order::factory()->inquiry()->create();
    pay($part, 100);
    pay($full, 1000);
    actingAs(editAdmin());

    $page = Livewire::test(ListOrders::class)
        ->assertTableColumnVisible('payment_status')
        ->filterTable('payment_status', ['partial', 'paid'])
        ->assertCanSeeTableRecords([$part, $full])
        ->assertCanNotSeeTableRecords([$unpaid, $inquiry]);
    expect($page->instance()->exportParams()['payment_status'])->toBe(['partial', 'paid']);

    $rows = paymentExportRows(['payment_status' => ['paid']]);
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toContain('Статус оплаты', 'Оплачено', 'Дата оплаты')
        ->and($rows[1])->toContain('Оплачен', 1000);
});

it('opens the settings page with the «Оплата» tab', function (): void {
    actingAs(editAdmin());

    Livewire::test(ManageOrderDeskSettings::class)
        ->assertFormFieldIsVisible('payments_enabled')
        ->fillForm(['payments_enabled' => true, 'payment_show_to_customer' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(OrderDeskSettings::class)->payments_enabled)->toBeTrue();
});

it('has «Оплата получена» in the manual order form only with the switch and the right (DO-06)', function (): void {
    manualOrders();
    $product = sellable(['base_price' => '1000.00']);
    actingAs(editAdmin());

    Livewire::test(CreateOrder::class)->assertFormFieldIsHidden('payment_received');

    payments();
    actingAs(staffWith(['orders.view', 'orders.create']));
    Livewire::test(CreateOrder::class)->assertFormFieldIsHidden('payment_received');

    actingAs(editAdmin());
    Livewire::test(CreateOrder::class)
        ->assertFormFieldIsVisible('payment_received')
        ->assertFormFieldIsHidden('payment_amount')
        ->fillForm(['buyer_mode' => 'new', 'customer_name' => 'Иван', 'customer_phone' => '+79001234567', 'items' => [['product_id' => $product->id, 'variant_id' => null, 'qty' => 1, 'price' => null]], 'delivery_method' => 'samovyvoz', 'source' => 'Телефон', 'consent' => true, 'consent_source' => 'verbal', 'payment_received' => true, 'payment_amount' => '250'])
        ->assertFormFieldIsVisible('payment_amount')
        ->call('openPreview')
        ->call('save');

    expect(Order::query()->sole()->paid_amount)->toBe('250.00');
});

it('answers an amount such as 1e3 with a message, not with an error page (PS-04)', function (string $action): void {
    payments();
    $order = paidOrder('1000.00');
    pay($order, 500);
    actingAs(editAdmin());

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->callAction($action, ['amount' => '1e3', 'paid_at' => now()->format('Y-m-d H:i'), 'comment' => 'Проверка'])
        ->assertNotified(__('payments.actions.failed'));

    expect(OrderPayment::query()->count())->toBe(1);
})->with(['add_payment', 'refund']);

it('ignores list filter values that are not strings (PS-06, TR-07, RP-12, RP-19)', function (): void {
    payments();
    $order = paidOrder('1000.00');
    pay($order, 1000);
    $ids = fn (array $params): array => OrderQuery::apply(Order::query(), $params)->pluck('orders.id')->all();

    expect($ids(['payment_status' => [['x' => 1], 5, null, 'paid']]))->toBe([$order->id])
        ->and($ids(['payment_status' => [['x' => 1]], 'has_tracking' => ['yes'], 'manager_id' => ['1'], 'quick' => ['x']]))->toBe([$order->id]);
});

it('says that the order was already created when the same page is saved again (DO-10)', function (): void {
    manualOrders();
    $product = sellable(['base_price' => '1000.00']);
    actingAs(editAdmin());
    $page = Livewire::test(CreateOrder::class)
        ->fillForm(['buyer_mode' => 'new', 'customer_name' => 'Иван', 'customer_phone' => '+79001234567', 'items' => [['product_id' => $product->id, 'variant_id' => null, 'qty' => 1, 'price' => null]], 'delivery_method' => 'samovyvoz', 'source' => 'Телефон', 'consent' => true, 'consent_source' => 'verbal']);

    $page->call('save');
    $number = Order::query()->sole()->number;
    $page->assertNotified(__('order_edit.page.order_created', ['number' => $number]));

    $page->call('save')
        ->assertNotified(__('order_desk.manual.already_created', ['number' => $number]))
        ->assertRedirect(OrderResource::getUrl('view', ['record' => Order::query()->sole()]));
    expect(Order::query()->count())->toBe(1);
});
