<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use App\Services\Export\OrdersExporter;
use App\Settings\OrderDeskSettings;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    manualOrders();
});

function createPage(?User $user = null): Testable
{
    actingAs($user ?? User::factory()->admin()->create());

    return Livewire::test(CreateOrder::class);
}

/** @return list<list<mixed>> */
function manualExportRows(): array
{
    $path = tempnam(sys_get_temp_dir(), 'manual').'.xlsx';
    app(OrdersExporter::class)->export([], $path);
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

it('shows no button and answers 403 while the switch is off or the permission is missing (DO-01)', function (): void {
    manualOrders(['manual_order_enabled' => false]);
    actingAs(User::factory()->admin()->create());
    Livewire::test(ListOrders::class)->assertActionHidden('create_order');
    $this->get(OrderResource::getUrl('create'))->assertForbidden();

    manualOrders();
    Livewire::test(ListOrders::class)->assertActionVisible('create_order');
    $this->get(OrderResource::getUrl('create'))->assertOk()->assertSee('Новый заказ');

    actingAs(staffWith(['orders.view']));
    Livewire::test(ListOrders::class)->assertActionHidden('create_order');
    $this->get(OrderResource::getUrl('create'))->assertForbidden();
});

it('creates an order from the form with a preview (DO-02, DO-09)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $customer = Customer::factory()->create(['name' => 'Пётр Опт', 'phone' => '+79005550011']);
    CustomerAddress::factory()->create(['customer_id' => $customer->id, 'address' => 'ул. Сохранённая, 7']);

    $page = createPage()
        ->set('data.customer_id', $customer->id)
        ->assertSet('data.customer_name', 'Пётр Опт')
        ->assertSet('data.customer_phone', '+79005550011')
        ->call('addProduct', $product->id.':0')
        ->call('addProduct', $product->id.':0')
        ->fillForm([
            'delivery_method' => 'samovyvoz',
            'consent' => true,
            'consent_source' => 'messenger',
        ])
        ->call('openPreview')
        ->assertActionMounted('confirmSave');

    expect(Order::query()->count())->toBe(0)
        ->and($page->get('preview.totals'))->not->toBeEmpty();

    $page->callMountedAction();
    $order = Order::query()->sole();

    expect($order->channel)->toBe(OrderChannel::Manual)
        ->and($order->customer_id)->toBe($customer->id)
        ->and($order->items->first()->qty)->toBe(2)
        ->and($product->fresh()->stock_qty)->toBe(3);
    $page->assertRedirect(OrderResource::getUrl('view', ['record' => $order]));
});

it('keeps the form and creates nothing without the consent box (DO-07)', function (): void {
    $product = sellable();

    createPage()
        ->call('addProduct', $product->id.':0')
        ->fillForm(['customer_name' => 'Анна', 'customer_phone' => '+79001112233', 'delivery_method' => 'samovyvoz', 'consent_source' => 'verbal'])
        ->call('openPreview')
        ->assertHasFormErrors(['consent'])
        ->call('save')
        ->assertHasFormErrors(['consent']);

    expect(Order::query()->count())->toBe(0);
});

it('shows the consent text of the setting on the form (DO-07)', function (): void {
    manualOrders(['manual_consent_text' => 'Скажите покупателю это.']);

    createPage()->assertSee('Скажите покупателю это.');
});

it('tells the card who entered the order, how the consent was given and where it came from (DO-07, DO-12)', function (): void {
    $actor = User::factory()->admin()->create(['name' => 'Иванов']);
    $order = createManual(manualData([manualItem(sellable())]), $actor);
    actingAs($actor);

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->assertSee('Создан вручную')
        ->assertSee('Получено устно по телефону, записал Иванов')
        ->assertSee('Телефон')
        ->assertDontSee('0.0.0.0');
});

it('adds «Создал» and «Откуда заказ» to the export only while manual orders are on (DO-12, EX-02)', function (): void {
    $actor = User::factory()->admin()->create(['name' => 'Иванов']);
    createManual(manualData([manualItem(sellable())]), $actor);

    $rows = manualExportRows();
    expect(array_slice($rows[0], -2))->toBe(['Создал', 'Откуда заказ'])
        ->and(array_slice($rows[1], -2))->toBe(['Иванов', 'Телефон'])
        ->and($rows[1])->toContain('Вручную');

    manualOrders(['manual_order_enabled' => false]);
    expect(manualExportRows()[0])->not->toContain('Создал', 'Откуда заказ');
});

it('has a live settings tab with the sentence for the policy (NF-81, NF-85)', function (): void {
    actingAs(User::factory()->admin()->create());

    Livewire::test(ManageOrderDeskSettings::class)
        ->assertFormFieldIsVisible('manual_order_enabled')
        ->assertFormSet(['policy_paragraph' => __('order_desk.manual.policy_paragraph')])
        ->fillForm(['manual_order_sources' => ['Звонок'], 'manual_order_status' => 'confirmed'])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(OrderDeskSettings::class);
    expect(app(OrderDeskSettings::class)->manual_order_sources)->toBe(['Звонок']);
});
