<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/tracking.php';

use App\Enums\OrderStatus;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Services\Export\OrdersExporter;
use App\Settings\OrderDeskSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    actingAs(editAdmin());
});

/** @return list<list<mixed>> */
function trackingExportRows(): array
{
    $path = tempnam(sys_get_temp_dir(), 'trk').'.xlsx';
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

it('has no action, column, filter, block or export column while off (TR-01)', function (): void {
    $order = confirmedOrder();

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])->assertActionHidden('tracking')->assertDontSee(__('order_desk.tracking.number'));
    Livewire::test(ListOrders::class)->assertTableColumnHidden('tracking_number')->assertTableFilterHidden('has_tracking');
    expect(trackingExportRows()[0])->not->toContain('Трек-номер', 'Служба доставки');
});

it('enters the number with the status and by the action, completed is read-only (TR-05, TR-07)', function (): void {
    tracking();
    $order = confirmedOrder();
    $page = Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->callAction('tracking', ['tracking_carrier' => 'cdek', 'tracking_number' => 'ab 123456'])
        ->assertHasNoActionErrors();
    expect($order->refresh()->tracking_number)->toBe('ab123456');

    $page->callAction('change_status', ['status' => OrderStatus::Shipped->value, 'tracking_carrier' => 'pochta', 'tracking_number' => '14000000000001'])
        ->assertHasNoActionErrors();
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped)->and($order->shipping_carrier)->toBe('pochta');

    $page->assertSee('14000000000001')->assertSee(__('order_desk.tracking.follow'));
    $page->callAction('change_status', ['status' => OrderStatus::Completed->value]);
    $page->assertActionHidden('tracking')->assertSee('14000000000001');
});

it('requires service and number in the status form when the setting is on (TR-05)', function (): void {
    tracking(['tracking_required' => true]);
    $order = confirmedOrder();

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->callAction('change_status', ['status' => OrderStatus::Shipped->value])
        ->assertHasActionErrors(['tracking_carrier', 'tracking_number']);

    expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);
});

it('has the column, the filter and the export columns while on (TR-07, EX-02)', function (): void {
    tracking();
    $with = confirmedOrder();
    setTracking($with, cdek('AAAA9999'));
    $without = confirmedOrder();

    Livewire::test(ListOrders::class)
        ->assertTableColumnExists('tracking_number')
        ->filterTable('has_tracking', 'yes')
        ->assertCanSeeTableRecords([$with])
        ->assertCanNotSeeTableRecords([$without]);

    $rows = collect(trackingExportRows());
    expect($rows[0])->toContain('Служба доставки', 'Трек-номер')
        ->and($rows->firstWhere(0, $with->number))->toContain('СДЭК', 'AAAA9999');
});

it('saves the services with the template rules, keeps stored codes and used services (TR-02, TR-03)', function (): void {
    tracking();
    $order = confirmedOrder();
    setTracking($order, cdek());
    $page = Livewire::test(ManageOrderDeskSettings::class)->assertFormFieldIsVisible('tracking_enabled');
    $keys = array_keys($page->get('data.shipping_carriers'));

    $page->assertFormFieldIsDisabled("shipping_carriers.{$keys[0]}.code")
        ->set("data.shipping_carriers.{$keys[0]}.url_template", 'http://no-https.example/{track}')
        ->call('save')
        ->assertHasFormErrors(["shipping_carriers.{$keys[0]}.url_template"]);

    // Removing the service of an order is refused, an unused one goes.
    $page = Livewire::test(ManageOrderDeskSettings::class);
    $carriers = $page->get('data.shipping_carriers');
    $keys = array_keys($carriers);
    unset($carriers[$keys[0]]);
    $page->set('data.shipping_carriers', $carriers)->call('save')->assertHasErrors(['data.shipping_carriers']);
    expect(collect(app(OrderDeskSettings::class)->shipping_carriers)->pluck('code'))->toContain('cdek');

    $page = Livewire::test(ManageOrderDeskSettings::class);
    $carriers = $page->get('data.shipping_carriers');
    unset($carriers[array_keys($carriers)[2]]);
    $page->set('data.shipping_carriers', $carriers)->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(OrderDeskSettings::class);
    expect(collect(app(OrderDeskSettings::class)->shipping_carriers)->pluck('code')->all())->toBe(['cdek', 'pochta', 'yandex', 'other']);
});

it('shows the link of a sample number with «Проверить» and requests nothing (TR-02)', function (): void {
    Http::preventStrayRequests();
    tracking();
    $page = Livewire::test(ManageOrderDeskSettings::class);
    $key = array_keys($page->get('data.shipping_carriers'))[0];

    $page->callAction(TestAction::make('check_template')->schemaComponent("shipping_carriers.{$key}.url_template"), ['number' => 'AB 123456'])
        ->assertNotified(__('order_desk.tracking.check_result'));
});

it('names the add button of the services «Добавить службу доставки» (TR-02)', function (): void {
    tracking();

    Livewire::test(ManageOrderDeskSettings::class)
        ->assertSee('Добавить службу доставки')
        ->assertDontSee('Добавить к службы доставки');
});
