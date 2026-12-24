<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/tracking.php';
require_once __DIR__.'/../../Support/reports.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/roles.php';

use App\Enums\AuditAction;
use App\Events\OrderChangedForReports;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Filament\Pages\SalesReports;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\Tables\OrdersTable;
use App\Models\AdminAuditEntry;
use App\Models\User;
use App\Services\Export\OrdersExporter;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderTimeline;
use App\Settings\OrderDeskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** @return list<string> */
function managerExportRow(array $params = []): array
{
    $path = tempnam(sys_get_temp_dir(), 'mgr').'.xlsx';
    app(OrdersExporter::class)->export($params, $path);
    $rows = SimpleExcelReader::create($path)->noHeaderRow()->getRows()->values()->all();
    unlink($path);

    return array_map(fn (array $row): string => implode('|', array_map(strval(...), $row)), $rows);
}

it('is all off by default: no column, filter, card action, field or export column (RP-12, NF-81)', function (): void {
    expect(app(OrderDeskSettings::class)->manager_field_enabled)->toBeFalse();
    $admin = editAdmin();
    $order = paidOrder();
    $order->forceFill(['manager_id' => $admin->id])->saveQuietly();
    actingAs($admin);

    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertActionHidden('manager')
        ->assertDontSee(__('order_desk.manager.field'));
    Livewire::test(ListOrders::class)->assertTableColumnHidden('manager.name')->assertTableFilterHidden('manager');
    expect(managerExportRow()[0])->not->toContain('Менеджер');
});

it('ignores the manager filter and parameter while off (RP-20)', function (): void {
    $admin = editAdmin();
    $mine = paidOrder();
    $mine->forceFill(['manager_id' => $admin->id])->saveQuietly();
    $other = paidOrder();
    actingAs($admin);

    $page = Livewire::withQueryParams(['filters' => ['manager' => ['value' => 'mine']]])->test(ListOrders::class)
        ->assertCanSeeTableRecords([$mine, $other]);
    expect($page->instance()->exportParams())->not->toHaveKey('manager_id');
});

it('shows the column, filters «Мои» per staff member and exports by it (RP-12, OR-01, OR-02)', function (): void {
    desk(['manager_field_enabled' => true]);
    $anna = User::factory()->admin()->create(['name' => 'Анна']);
    $boris = User::factory()->admin()->create(['name' => 'Борис']);
    $hers = paidOrder();
    $hers->forceFill(['manager_id' => $anna->id])->saveQuietly();
    $his = paidOrder();
    $his->forceFill(['manager_id' => $boris->id])->saveQuietly();

    actingAs($anna);
    $page = Livewire::test(ListOrders::class)->assertTableColumnExists('manager.name')
        ->filterTable('manager', 'mine')->assertCanSeeTableRecords([$hers])->assertCanNotSeeTableRecords([$his]);
    expect($page->instance()->exportParams()['manager_id'])->toBe($anna->id);
    $rows = managerExportRow($page->instance()->exportParams());
    expect($rows[0])->toEndWith('|Менеджер')->and($rows)->toHaveCount(2)->and($rows[1])->toEndWith('|Анна');

    actingAs($boris);
    Livewire::test(ListOrders::class)->filterTable('manager', 'mine')
        ->assertCanSeeTableRecords([$his])->assertCanNotSeeTableRecords([$hers])
        ->filterTable('manager', $anna->id)->assertCanSeeTableRecords([$hers]);
});

it('changes the responsible by hand with the change log, the audit entry and the report event (RP-12)', function (): void {
    desk(['manager_field_enabled' => true]);
    $admin = editAdmin();
    $new = User::factory()->manager()->create(['name' => 'Новый Ответственный']);
    $order = paidOrder();
    actingAs($admin);
    Event::fake([OrderChangedForReports::class]);

    $version = (int) $order->refresh()->version;
    Livewire::test(ViewOrder::class, ['record' => $order->uuid])
        ->assertSee(__('order_desk.manager.none'))
        ->callAction('manager', ['manager_id' => $new->id])
        ->assertHasNoActionErrors()
        ->assertSee('Новый Ответственный');

    expect($order->refresh()->manager_id)->toBe($new->id)->and((int) $order->version)->toBe($version + 1);
    Event::assertDispatched(OrderChangedForReports::class);
    $log = $order->editLog()->where('field', 'manager')->firstOrFail();
    expect([$log->old_value, $log->new_value, $log->user_id])->toBe([null, 'Новый Ответственный', $admin->id]);
    $rows = collect(app(OrderTimeline::class)->for($order->refresh()))->flatMap(fn (array $entry): array => $entry['rows']);
    expect($rows->pluck('title')->all())->toContain(__('order_edit.fields.manager'));
    expect(AdminAuditEntry::query()->where('action', AuditAction::OrderManagerChanged->value)->count())->toBe(1);

    // Empty is allowed, the same value changes nothing.
    app(OrderService::class)->setManager($order->id, (int) $order->version, null, $admin);
    expect($order->refresh()->manager_id)->toBeNull();
    app(OrderService::class)->setManager($order->id, (int) $order->version, null, $admin);
    expect($order->editLog()->where('field', 'manager')->count())->toBe(2);
});

it('needs orders.update, an active staff member, the current version and the switch (RP-12)', function (): void {
    desk(['manager_field_enabled' => true]);
    $order = paidOrder();
    $viewer = staffWith(['orders.view']);
    $inactive = User::factory()->manager()->create(['is_active' => false]);
    $service = app(OrderService::class);

    actingAs($viewer);
    Livewire::test(ViewOrder::class, ['record' => $order->uuid])->assertActionHidden('manager');
    expect(fn () => $service->setManager($order->id, (int) $order->refresh()->version, $viewer->id, $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->setManager($order->id, (int) $order->version, $inactive->id, editAdmin()))->toThrow(SalesException::class)
        ->and(fn () => $service->setManager($order->id, (int) $order->version + 5, $viewer->id, editAdmin()))->toThrow(ConcurrentEditException::class);

    desk(['manager_field_enabled' => false]);
    expect(fn () => $service->setManager($order->id, (int) $order->version, $viewer->id, editAdmin()))->toThrow(SalesException::class)
        ->and($order->refresh()->manager_id)->toBeNull();
});

it('is switched on by the «Менеджер» tab (NF-81)', function (): void {
    actingAs(editAdmin());

    Livewire::test(ManageOrderDeskSettings::class)->fillForm(['manager_field_enabled' => true])->call('save')->assertHasNoFormErrors();

    expect(app(OrderDeskSettings::class)->manager_field_enabled)->toBeTrue();
});

it('links report rows only to filters the list offers now (RP-11)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-15 12:00:00', config('app.timezone')));
    reportSettings();
    actingAs(editAdmin());
    $page = fn (): SalesReports => Livewire::test(SalesReports::class)->instance();

    expect($page()->ordersUrl('managers', '5'))->toBeNull()
        ->and($page()->ordersUrl('payments', 'paid'))->toBeNull()
        ->and($page()->ordersUrl('channels', 'manual'))->toBeNull()
        ->and($page()->ordersUrl('channels', 'web'))->toContain('tab=all')->toContain('filters%5Bchannel%5D%5Bvalue%5D=web');

    desk(['manager_field_enabled' => true, 'payments_enabled' => true, 'manual_order_enabled' => true]);

    expect($page()->ordersUrl('managers', '5'))->toContain('filters%5Bmanager%5D%5Bvalue%5D=5')
        // «Не назначен» has no filter value.
        ->and($page()->ordersUrl('managers', ''))->toBeNull()
        ->and($page()->ordersUrl('payments', 'paid'))->toContain('filters%5Bpayment_status%5D%5Bvalues%5D%5B0%5D=paid')
        ->and($page()->ordersUrl('channels', 'manual'))->toContain('filters%5Bchannel%5D%5Bvalue%5D=manual');
});

it('opens the list filtered by a report link (RP-11)', function (): void {
    desk(['payments_enabled' => true]);
    $admin = editAdmin();
    $paid = paidOrder();
    pay($paid, 1000);
    $unpaid = paidOrder();
    actingAs($admin);

    Livewire::withQueryParams(['tab' => 'all', 'filters' => ['payment_status' => ['values' => ['paid']]]])
        ->test(ListOrders::class)->assertCanSeeTableRecords([$paid])->assertCanNotSeeTableRecords([$unpaid]);
});

it('ignores filter values of a wrong shape sent by a client instead of failing (RP-20)', function (): void {
    desk(['manager_field_enabled' => true, 'manual_order_enabled' => true, 'saved_views_enabled' => true, 'payments_enabled' => true]);
    actingAs(editAdmin());
    $order = paidOrder();

    foreach (['manager', 'quick', 'channel', 'status', 'type', 'source', 'delivery_method'] as $filter) {
        $page = Livewire::test(ListOrders::class)
            ->set("tableFilters.{$filter}.value", [['x']])
            ->set("tableDeferredFilters.{$filter}.value", ['x'])
            ->call('applyTableFilters')
            ->assertOk()
            ->assertCanSeeTableRecords([$order]);
        expect($page->instance()->exportParams())->toBe([], $filter)
            ->and(app(OrdersExporter::class)->query([$filter === 'manager' ? 'manager_id' : $filter => ['x']])->count())->toBe(1);
    }

    expect(OrdersTable::managerId(['1']))->toBeNull()
        ->and(OrdersTable::quick(['expiring_today']))->toBeNull()
        ->and(OrdersTable::channel(['web']))->toBeNull();
});

it('opens the list when the address holds filter values of a wrong shape (RP-20)', function (): void {
    desk(['manager_field_enabled' => true, 'manual_order_enabled' => true, 'payments_enabled' => true]);
    actingAs(editAdmin());
    $order = paidOrder();

    Livewire::withQueryParams(['filters' => [
        'manager' => ['value' => ['x']], 'channel' => ['value' => [['y']]], 'status' => 'text',
        'payment_status' => ['values' => [['z']]], 'period' => ['created_from' => ['x']], 'campaign' => ['campaign' => ['x']],
    ]])->test(ListOrders::class)->assertOk()->assertCanSeeTableRecords([$order]);
});
