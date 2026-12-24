<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/tracking.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/roles.php';
require_once __DIR__.'/../../Support/variants.php';

use App\Enums\AdminTable;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\ViewPeriod;
use App\Exceptions\TableViewException;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\AdminTableView;
use App\Models\Order;
use App\Models\ProductImage;
use App\Services\Admin\TableViewPresets;
use App\Services\Admin\TableViewService;
use App\Services\Export\OrdersExporter;
use App\Settings\OrderDeskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0, 'low_stock_threshold' => 5]);
    $this->travelTo(CarbonImmutable::parse('2026-03-15 12:00:00', config('app.timezone')));
});

/** Every feature of the views on. */
function viewsOn(array $values = []): void
{
    desk([
        'saved_views_enabled' => true, 'payments_enabled' => true, 'tracking_enabled' => true,
        'manual_order_enabled' => true, 'manager_field_enabled' => true, ...$values,
    ]);
}

/** A plain order with exactly these columns, no items. */
function viewOrder(array $attributes = [], OrderType $type = OrderType::Order): Order
{
    $order = Order::factory()->{$type->value}()->create();
    $order->forceFill(['status' => OrderStatus::New, 'total' => '100.00', ...$attributes])->saveQuietly();

    return $order;
}

/** @return list<string> */
function presetCodes(AdminTable $table): array
{
    return array_keys(app(TableViewPresets::class)->visible($table));
}

it('has no menu, presets or extra filters while off and ignores ?view= (RP-18, RP-20)', function (): void {
    actingAs(editAdmin());
    $order = viewOrder();

    Livewire::test(ListOrders::class)
        ->assertDontSee(__('table_views.button'))
        ->assertActionDoesNotExist('view_save')
        ->assertTableFilterHidden('quick');
    Livewire::test(ListProducts::class)
        ->assertActionDoesNotExist('view_save')
        ->assertTableFilterHidden('no_cost');
    expect(presetCodes(AdminTable::Orders))->toBe([])->and(presetCodes(AdminTable::Products))->toBe([]);

    Livewire::withQueryParams(['view' => 'new'])->test(ListOrders::class)
        ->assertSet('tableView', null)->assertCanSeeTableRecords([$order]);
});

it('offers a preset only while its feature is on and it is not hidden (RP-19)', function (): void {
    desk(['saved_views_enabled' => true]);
    expect(presetCodes(AdminTable::Orders))->toBe(['new', 'expiring_today'])
        ->and(presetCodes(AdminTable::Products))->toBe(['low_stock', 'out_of_stock', 'no_photo', 'no_cost', 'disabled']);

    viewsOn();
    expect(presetCodes(AdminTable::Orders))->toBe(['new', 'mine', 'expiring_today', 'awaiting_payment', 'paid_not_shipped', 'shipped_no_tracking', 'manual']);

    desk(['manager_field_enabled' => false, 'tracking_enabled' => false, 'saved_views_hidden_presets' => ['new', 'no_cost']]);
    expect(presetCodes(AdminTable::Orders))->toBe(['expiring_today', 'awaiting_payment', 'paid_not_shipped', 'manual'])
        ->and(presetCodes(AdminTable::Products))->not->toContain('no_cost');
});

it('gives the expected rows for every order preset (RP-19, RP-24)', function (): void {
    viewsOn();
    $admin = editAdmin();
    actingAs($admin);

    $fresh = viewOrder();
    $mine = viewOrder(['status' => OrderStatus::Confirmed, 'manager_id' => $admin->id, 'payment_status' => PaymentStatus::Paid]);
    $expiring = viewOrder(['status' => OrderStatus::Reserved, 'reserved_until' => now()->addHours(3)], OrderType::Reservation);
    $later = viewOrder(['status' => OrderStatus::Reserved, 'reserved_until' => now()->addDays(2)], OrderType::Reservation);
    $partial = viewOrder(['status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Partial]);
    $cancelled = viewOrder(['status' => OrderStatus::Cancelled]);
    $zero = viewOrder(['total' => '0.00', 'status' => OrderStatus::Confirmed]);
    $shipped = viewOrder(['status' => OrderStatus::Shipped, 'payment_status' => PaymentStatus::Paid]);
    $numbered = viewOrder(['status' => OrderStatus::Shipped, 'tracking_number' => 'AB1234', 'payment_status' => PaymentStatus::Paid]);
    $manual = viewOrder(['channel' => OrderChannel::Manual, 'status' => OrderStatus::Completed]);
    $all = [$fresh, $mine, $expiring, $later, $partial, $cancelled, $zero, $shipped, $numbered, $manual];

    $expected = [
        'new' => [$fresh],
        'mine' => [$mine],
        'expiring_today' => [$expiring],
        'awaiting_payment' => [$fresh, $partial],
        'paid_not_shipped' => [$mine],
        'shipped_no_tracking' => [$shipped],
        'manual' => [$manual],
    ];

    foreach ($expected as $code => $records) {
        $hidden = array_values(array_filter($all, fn (Order $order): bool => ! in_array($order, $records, true)));
        $page = Livewire::test(ListOrders::class)->callAction('view_preset_'.$code)
            ->assertSet('tableView', $code)
            ->assertCanSeeTableRecords($records)
            ->assertCanNotSeeTableRecords($hidden);
        $page->assertSee(__('table_views.button_with', ['name' => __('table_views.presets.'.$code)]));
    }
});

it('opens a view by the address and resets it (RP-23)', function (): void {
    viewsOn();
    actingAs(editAdmin());
    $fresh = viewOrder();
    $done = viewOrder(['status' => OrderStatus::Completed]);

    $page = Livewire::withQueryParams(['view' => 'new'])->test(ListOrders::class)
        ->assertCanSeeTableRecords([$fresh])->assertCanNotSeeTableRecords([$done]);
    expect($page->instance()->exportParams()['status'])->toBe('new');

    $page->callAction('view_reset')->assertSet('tableView', null)->assertCanSeeTableRecords([$fresh, $done]);

    // Unknown codes and numbers open the default list without an error.
    Livewire::withQueryParams(['view' => 'nothing'])->test(ListOrders::class)->assertOk()->assertSet('tableView', null);
    Livewire::withQueryParams(['view' => '999999'])->test(ListOrders::class)->assertOk()->assertSet('tableView', null)
        ->assertCanSeeTableRecords([$fresh, $done]);
});

it('exports what the applied view shows (RP-23)', function (): void {
    viewsOn();
    actingAs(editAdmin());
    $manual = viewOrder(['channel' => OrderChannel::Manual]);
    viewOrder();

    $page = Livewire::test(ListOrders::class)->callAction('view_preset_manual');
    $params = $page->instance()->exportParams();

    expect($params['channel'])->toBe('manual')
        ->and(app(OrdersExporter::class)->query($params)->pluck('id')->all())->toBe([$manual->id])
        ->and($page->filterTable('phone_verified', true)->instance()->exportParams())->toHaveKey('phone_verified');
});

it('gives each staff member their own «Мои» (RP-22, RP-24)', function (): void {
    viewsOn();
    $anna = editAdmin();
    $boris = editAdmin();
    $hers = viewOrder(['manager_id' => $anna->id]);
    $his = viewOrder(['manager_id' => $boris->id]);

    actingAs($anna);
    Livewire::test(ListOrders::class)->callAction('view_preset_mine')->assertCanSeeTableRecords([$hers])->assertCanNotSeeTableRecords([$his]);
    actingAs($boris);
    Livewire::test(ListOrders::class)->callAction('view_preset_mine')->assertCanSeeTableRecords([$his])->assertCanNotSeeTableRecords([$hers]);
});

it('saves the current tab, filters, sort and columns, never the search, and applies them again (RP-21, RP-22)', function (): void {
    viewsOn();
    $admin = editAdmin();
    actingAs($admin);
    $order = viewOrder();
    $other = viewOrder(['status' => OrderStatus::Confirmed]);

    Livewire::test(ListOrders::class)
        ->set('activeTab', 'order')
        ->filterTable('status', 'new')
        ->filterTable('period', ['created_from' => '2026-03-09', 'created_until' => '2026-03-15'])
        ->sortTable('total', 'desc')
        ->toggleAllTableColumns(false)
        ->searchTable('+7999')
        ->callAction('view_save', ['name' => 'Новые за неделю', 'period' => '7d'])
        ->assertHasNoActionErrors();

    $view = AdminTableView::query()->sole();
    expect($view->user_id)->toBe($admin->id)
        ->and($view->table_key)->toBe(AdminTable::Orders)
        ->and($view->state['tab'])->toBe('order')
        ->and($view->state['filters']['status'])->toBe(['value' => 'new'])
        ->and($view->state['filters']['period'])->toBe(['preset' => '7d'])
        ->and($view->state['sort'])->toBe('total:desc')
        ->and($view->state['columns'])->not->toContain('channel')
        ->and(json_encode($view->state))->not->toContain('+7999');

    // Eight days later «the last 7 days» moved on.
    $this->travel(8)->days();
    $later = viewOrder(['created_at' => now()]);
    $page = Livewire::test(ListOrders::class)->callAction('view_saved_'.$view->id)
        ->assertSet('activeTab', 'order')
        ->assertSet('tableSearch', '')
        ->assertSet('tableSort', 'total:desc')
        ->assertCanSeeTableRecords([$later])
        ->assertCanNotSeeTableRecords([$order, $other]);
    expect($page->instance()->tableFilters['period']['created_from'])->toStartWith(CarbonImmutable::today()->subDays(6)->format('Y-m-d'));
});

it('drops unknown filters, values and columns and survives a switched-off feature (RP-22)', function (): void {
    viewsOn();
    $admin = editAdmin();
    actingAs($admin);
    $order = viewOrder();
    $view = AdminTableView::factory()->create(['user_id' => $admin->id, 'state' => [
        'tab' => 'gone', 'sort' => 'gone:asc', 'columns' => ['gone', 'number'],
        'filters' => [
            'renamed_filter' => ['value' => 'x'], 'status' => ['value' => 'renamed_value'],
            'payment_status' => ['values' => ['paid']], 'manager' => ['value' => 'mine'], 'campaign' => 'not an array',
        ],
    ]]);
    desk(['payments_enabled' => false, 'manager_field_enabled' => false]);

    Livewire::test(ListOrders::class)->callAction('view_saved_'.$view->id)
        ->assertOk()->assertSet('activeTab', 'all')->assertSet('tableSort', null)->assertCanSeeTableRecords([$order]);
});

it('keeps personal views to their owner and shared views behind table_views.manage (RP-21)', function (): void {
    viewsOn();
    $owner = editAdmin();
    $clerk = staffWith(['orders.view']);
    $service = app(TableViewService::class);
    $own = $service->create(AdminTable::Orders, $owner, 'Моё', ['filters' => []], false);
    $shared = $service->create(AdminTable::Orders, $owner, 'Всем', ['filters' => []], true);

    expect($service->visible(AdminTable::Orders, $clerk)['own'])->toHaveCount(0)
        ->and($service->visible(AdminTable::Orders, $clerk)['shared']->pluck('id')->all())->toBe([$shared->id])
        ->and($service->find($own->id, AdminTable::Orders, $clerk))->toBeNull()
        ->and($service->find($own->id, AdminTable::Products, $owner))->toBeNull()
        ->and(fn () => $service->create(AdminTable::Orders, $clerk, 'Чужое', [], true))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->sync(AdminTable::Orders, $clerk, true, [], []))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->create(AdminTable::Products, $clerk, 'Товары', [], false))->toThrow(AuthorizationException::class)
        // A move to the shared group needs the permission too.
        ->and(function () use ($service, $clerk): void {
            $mine = $service->create(AdminTable::Orders, $clerk, 'Своё', [], false);
            $service->sync(AdminTable::Orders, $clerk, false, [['id' => $mine->id, 'name' => 'Своё', 'shared' => true]], [$mine->id]);
        })->toThrow(AuthorizationException::class);

    // Someone else's view id in my rows is ignored.
    $service->sync(AdminTable::Orders, $clerk, false, [['id' => $own->id, 'name' => 'Взлом']], [$own->id]);
    expect($own->refresh()->name)->toBe('Моё');

    actingAs($clerk);
    Livewire::withQueryParams(['view' => (string) $own->id])->test(ListOrders::class)->assertSet('tableView', null);
    Livewire::test(ListOrders::class)->assertActionExists('view_saved_'.$shared->id)->assertActionDoesNotExist('view_saved_'.$own->id);

    $owner->delete();
    expect(AdminTableView::query()->whereKey($own->id)->exists())->toBeFalse()
        ->and(AdminTableView::query()->whereKey($shared->id)->exists())->toBeTrue();
});

it('limits names and counts (RP-21, RP-22)', function (): void {
    viewsOn();
    $user = editAdmin();
    $service = app(TableViewService::class);
    $service->create(AdminTable::Orders, $user, 'Дубль', [], false);

    expect(fn () => $service->create(AdminTable::Orders, $user, ' дубль ', [], false))->toThrow(TableViewException::class)
        ->and(fn () => $service->create(AdminTable::Orders, $user, str_repeat('я', 61), [], false))->toThrow(TableViewException::class)
        ->and(fn () => $service->create(AdminTable::Orders, $user, '  ', [], false))->toThrow(TableViewException::class)
        ->and(fn () => $service->create(AdminTable::Orders, $user, 'Большое', ['x' => str_repeat('a', TableViewService::STATE_BYTES)], false))->toThrow(TableViewException::class);
    // The same name in the other group and on the other table is fine.
    $service->create(AdminTable::Orders, $user, 'Дубль', [], true);
    $service->create(AdminTable::Products, $user, 'Дубль', [], false);

    foreach (range(2, TableViewService::LIMIT) as $i) {
        $service->create(AdminTable::Orders, $user, 'Вид '.$i, [], false);
    }

    expect(fn () => $service->create(AdminTable::Orders, $user, 'Двадцать первый', [], false))->toThrow(TableViewException::class);
});

it('renames, reorders, shares and deletes in «Управлять…» (RP-21)', function (): void {
    viewsOn();
    $user = editAdmin();
    actingAs($user);
    $service = app(TableViewService::class);
    $first = $service->create(AdminTable::Orders, $user, 'Первое', [], false);
    $second = $service->create(AdminTable::Orders, $user, 'Второе', [], false);
    $third = $service->create(AdminTable::Orders, $user, 'Третье', [], false);

    Livewire::test(ListOrders::class)->callAction('view_manage', [
        'own' => [
            ['id' => $second->id, 'name' => 'Второе новое', 'shared' => false],
            ['id' => $first->id, 'name' => 'Первое', 'shared' => true],
        ],
        'shared' => [],
    ])->assertHasNoActionErrors();

    expect($second->refresh()->position)->toBe(1)->and($second->name)->toBe('Второе новое')
        ->and($first->refresh()->user_id)->toBeNull()
        ->and(AdminTableView::query()->whereKey($third->id)->exists())->toBeFalse();
});

it('keeps a view created while «Управлять…» was open (RP-21)', function (): void {
    viewsOn();
    $user = editAdmin();
    $other = editAdmin();
    actingAs($user);
    $service = app(TableViewService::class);
    $old = $service->create(AdminTable::Orders, $user, 'Общее старое', ['filters' => []], true);

    $page = Livewire::test(ListOrders::class)->mountAction('view_manage');
    $new = $service->create(AdminTable::Orders, $other, 'Общее новое', ['filters' => []], true);
    $own = $service->create(AdminTable::Orders, $user, 'Моё из другой вкладки', ['filters' => []], false);
    $page->callMountedAction()->assertHasNoActionErrors();

    expect(AdminTableView::query()->whereKey([$old->id, $new->id, $own->id])->count())->toBe(3);

    // What was listed and removed from the form is deleted, the new one still is not.
    $service->sync(AdminTable::Orders, $user, true, [], [$old->id]);
    expect(AdminTableView::query()->pluck('id')->sort()->values()->all())->toBe([$new->id, $own->id]);
});

it('does not apply the channel «Вручную» while manual orders are off (RP-20)', function (): void {
    actingAs(editAdmin());
    $manual = viewOrder(['channel' => OrderChannel::Manual]);
    $web = viewOrder();

    $page = Livewire::withQueryParams(['filters' => ['channel' => ['value' => 'manual']]])->test(ListOrders::class)
        ->assertCanSeeTableRecords([$manual, $web]);
    expect($page->instance()->exportParams())->not->toHaveKey('channel');

    desk(['manual_order_enabled' => true]);
    $page = Livewire::withQueryParams(['filters' => ['channel' => ['value' => 'manual']]])->test(ListOrders::class)
        ->assertCanSeeTableRecords([$manual])->assertCanNotSeeTableRecords([$web]);
    expect($page->instance()->exportParams()['channel'])->toBe('manual');
});

it('has the low stock and no cost product filters and presets (RP-19, RP-20)', function (): void {
    viewsOn();
    actingAs(editAdmin());
    $low = sellable(['stock_qty' => 7, 'reserved_qty' => 4]);
    $enough = sellable(['stock_qty' => 50]);
    $out = sellable(['stock_qty' => 0]);
    $untracked = sellable(['stock_qty' => null]);
    $color = optionWith('Цвет', ['красный', 'синий']);
    $card = variantCard([], $color);
    variantOf($card, [$color->values[0]], ['stock_qty' => 2, 'cost_price' => null]);
    variantOf($card, [$color->values[1]], ['stock_qty' => 90, 'cost_price' => '10.00']);
    $priced = sellable(['stock_qty' => 50, 'cost_price' => '5.00', 'is_active' => false]);
    ProductImage::factory()->create(['product_id' => $priced->id]);

    $rows = fn (string $code) => Livewire::test(ListProducts::class)->callAction('view_preset_'.$code);
    $rows('low_stock')->assertCanSeeTableRecords([$low, $card])->assertCanNotSeeTableRecords([$enough, $out, $untracked, $priced]);
    $rows('out_of_stock')->assertCanSeeTableRecords([$out])->assertCanNotSeeTableRecords([$low, $enough]);
    $rows('no_photo')->assertCanSeeTableRecords([$low, $enough])->assertCanNotSeeTableRecords([$priced]);
    $rows('no_cost')->assertCanSeeTableRecords([$low, $enough, $card])->assertCanNotSeeTableRecords([$priced]);
    $rows('disabled')->assertCanSeeTableRecords([$priced])->assertCanNotSeeTableRecords([$low, $card]);

    // The filters work without a view too, and not at all while saved views are off.
    Livewire::test(ListProducts::class)->filterTable('stock', 'low')->assertCanSeeTableRecords([$low])->assertCanNotSeeTableRecords([$enough]);
    desk(['saved_views_enabled' => false]);
    Livewire::withQueryParams(['filters' => ['stock' => ['value' => 'low']]])->test(ListProducts::class)
        ->assertCanSeeTableRecords([$low, $enough]);
});

it('saves a product view with the toggle filters (RP-22)', function (): void {
    viewsOn();
    actingAs(editAdmin());

    Livewire::test(ListProducts::class)
        ->filterTable('no_photos')->filterTable('is_active', false)
        ->callAction('view_save', ['name' => 'Без фото выключенные'])
        ->assertHasNoActionErrors();

    $view = AdminTableView::query()->sole();
    expect($view->table_key)->toBe(AdminTable::Products)
        ->and($view->state['filters'])->toEqual(['no_photos' => ['isActive' => true], 'is_active' => ['value' => '0']]);
});

it('detects a relative period (RP-22)', function (): void {
    expect(ViewPeriod::detect('2026-03-15', '2026-03-15'))->toBe(ViewPeriod::Today)
        ->and(ViewPeriod::detect('2026-03-09', null))->toBe(ViewPeriod::Week)
        ->and(ViewPeriod::detect('2026-03-01', '2026-03-15'))->toBe(ViewPeriod::ThisMonth)
        ->and(ViewPeriod::detect('2026-01-01', '2026-01-31'))->toBeNull();
});

it('stores the unticked presets as hidden (RP-19)', function (): void {
    actingAs(editAdmin());
    $all = array_keys(app(TableViewPresets::class)->settingOptions());

    Livewire::test(ManageOrderDeskSettings::class)
        ->assertFormSet(['saved_views_hidden_presets' => $all])
        ->fillForm(['saved_views_enabled' => true, 'saved_views_hidden_presets' => array_values(array_diff($all, ['new', 'disabled']))])
        ->call('save')->assertHasNoFormErrors();

    expect(app(OrderDeskSettings::class)->saved_views_hidden_presets)->toBe(['new', 'disabled']);
    Livewire::test(ManageOrderDeskSettings::class)->assertFormSet(['saved_views_hidden_presets' => array_values(array_diff($all, ['new', 'disabled']))]);
});

it('opens the list with a view within the query budget of NF-02', function (): void {
    viewsOn();
    actingAs(editAdmin());
    viewOrder();
    DB::enableQueryLog();

    Livewire::test(ListOrders::class);

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(30);
});
