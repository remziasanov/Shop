<?php

declare(strict_types=1);

use App\Enums\AdminTable;
use App\Enums\OrderStatus;
use App\Enums\ReturnState;
use App\Enums\StockDocumentStatus;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\OrderReturns\Pages\CreateOrderReturn;
use App\Filament\Resources\OrderReturns\Pages\EditOrderReturn;
use App\Filament\Resources\OrderReturns\Pages\ListOrderReturns;
use App\Filament\Resources\OrderReturns\Pages\ViewOrderReturn;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\OrderReturn;
use App\Services\Admin\TableViewPresets;
use App\Services\Notifications\Messages\NewRequestMessage;
use App\Services\Orders\OrderTimeline;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;
use App\Settings\WarehouseSettings;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/payments.php';

beforeEach(function (): void {
    returnsOn();
    $this->admin = returnAdmin();
    $this->actingAs($this->admin);
});

it('has no resource, route, block or button while returns are off (RT-01)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $return = returned($order, [0 => 1], user: $this->admin);
    warehouse(['returns_enabled' => false]);

    expect(OrderReturnResource::canAccess())->toBeFalse()
        ->and(app(TableViewPresets::class)->visible(AdminTable::Orders))->not->toHaveKey('returns_unpaid');
    $this->get('/admin/order-returns')->assertNotFound();
    $this->get('/admin/order-returns/create?order='.$order->id)->assertNotFound();
    $this->get('/admin/order-returns/'.$return->id)->assertNotFound();
    $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->assertDontSee(__('returns.actions.create'))->assertDontSee(__('returns.fields.money'));
    Livewire::test(ListOrders::class)->assertTableColumnHidden('return_state')->assertTableFilterHidden('return_state');
});

it('offers «Оформить возврат» on a completed order and disables it elsewhere with the reason (RT-21)', function (): void {
    $done = soldOrder([[sellable(), 2, '100.00']]);
    $open = soldOrder([[sellable(), 2, '100.00']], ['status' => OrderStatus::Confirmed]);

    Livewire::test(ViewOrder::class, ['record' => $done->uuid])->assertActionVisible('create_return')->assertActionEnabled('create_return');
    Livewire::test(ViewOrder::class, ['record' => $open->uuid])->assertActionVisible('create_return')->assertActionDisabled('create_return');

    $this->actingAs(staffWith(['dashboard.view', 'orders.view', 'returns.view']));
    Livewire::test(ViewOrder::class, ['record' => $done->uuid])->assertActionHidden('create_return');
});

it('creates and edits a draft from the form and posts it from the view (RT-03…RT-06)', function (): void {
    $product = sellable(['stock_qty' => 3]);
    $order = soldOrder([[$product, 2, '100.00']]);
    $this->get('/admin/order-returns/create?order='.$order->id)->assertOk()->assertSee($product->sku);
    $this->get('/admin/order-returns/create?order=999999')->assertNotFound();

    $page = Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class);
    $key = array_key_first($page->get('data.lines'));
    $page->set('data.reason', 'not_suitable')->set("data.lines.{$key}.qty", 1)->call('create')->assertHasNoFormErrors();

    $return = OrderReturn::query()->sole();
    expect($return->goods_amount)->toBe('100.00');

    $edit = Livewire::test(EditOrderReturn::class, ['record' => $return->id]);
    $key = array_key_first($edit->get('data.lines'));
    $edit->set("data.lines.{$key}.qty", 2)->call('save')->assertHasNoFormErrors();
    expect($return->fresh()->goods_amount)->toBe('200.00');

    Livewire::test(ViewOrderReturn::class, ['record' => $return->id])->assertActionVisible('post')->callAction('post')->assertHasNoActionErrors();

    expect($return->fresh()->status)->toBe(StockDocumentStatus::Posted)
        ->and($product->refresh()->stock_qty)->toBe(5)
        ->and($order->refresh()->return_state)->toBe(ReturnState::Full);
});

it('refuses on an open page once the switch is turned off (RT-01)', function (): void {
    $order = soldOrder([[sellable(), 1, '100.00']]);
    $draft = draftReturn($order, [0 => 1], user: $this->admin);
    $view = Livewire::test(ViewOrderReturn::class, ['record' => $draft->id]);
    warehouse(['returns_enabled' => false]);

    $view->assertActionHidden('post');
    expect($draft->fresh()->status)->toBe(StockDocumentStatus::Draft);
});

it('refunds in the posting form only with marks on, the right and something paid (RT-13)', function (): void {
    payments();
    $order = soldOrder([[sellable(), 1, '100.00']]);
    pay($order, 100, $this->admin);
    $draft = draftReturn($order->refresh(), [0 => 1], user: $this->admin);

    Livewire::test(ViewOrderReturn::class, ['record' => $draft->id])
        ->callAction('post', ['mark_refunded' => true, 'method' => 'other', 'method_other' => 'Наличные'])->assertHasNoActionErrors();

    expect($draft->fresh()->activeRefund()?->amount)->toBe('100.00');
    Livewire::test(ViewOrderReturn::class, ['record' => $draft->id])->assertActionHidden('markRefunded')->assertSee(__('returns.money.online_note'));
});

it('shows the block in the order card with one query for it and lists in the card history (RT-21, NF-109)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $return = returned($order, [0 => 1], user: $this->admin);

    $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->assertSee($return->number)->assertSee(__('returns.state.partial'));

    DB::enableQueryLog();
    $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
    $blockQueries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => (bool) preg_match('/from ["`]order_returns["`]/', $sql));
    DB::disableQueryLog();
    expect($blockQueries)->toHaveCount(1);

    $rows = collect(app(OrderTimeline::class)->for($order->refresh()))->flatMap->rows;
    expect($rows->pluck('title')->implode('|'))->toContain(__('order_edit.fields.return_posted'));

    expect((new NewRequestMessage)->render($order->refresh()))->toContain('Возврат: частичный');
});

it('filters orders by the return axis and «деньги не возвращены» (RT-21)', function (): void {
    payments(['saved_views_enabled' => true]);
    $partial = soldOrder([[sellable(), 2, '100.00']]);
    $full = soldOrder([[sellable(), 1, '100.00']]);
    $none = soldOrder([[sellable(), 1, '100.00']]);
    returned($partial, [0 => 1], user: $this->admin);
    pay($full, 100, $this->admin);
    $paidBack = returned($full->refresh(), [0 => 1], user: $this->admin);
    app(ReturnService::class)->markRefunded($paidBack->id, $paidBack->version, new RefundMark, $this->admin);

    Livewire::test(ListOrders::class)->filterTable('return_state', 'full')->assertCanSeeTableRecords([$full])->assertCanNotSeeTableRecords([$partial, $none]);
    Livewire::test(ListOrders::class)->filterTable('quick', 'returns_unpaid')->assertCanSeeTableRecords([$partial])->assertCanNotSeeTableRecords([$full, $none]);
    Livewire::test(ListOrderReturns::class)->filterTable('unpaid', true)
        ->assertCanSeeTableRecords(OrderReturn::query()->where('order_id', $partial->id)->get())
        ->assertCanNotSeeTableRecords([$paidBack]);
});

it('saves the returns settings tab (NF-106)', function (): void {
    Livewire::test(ManageWarehouseSettings::class)
        ->fillForm(['returns_enabled' => true, 'returns_warn_days' => 14, 'returns_dispositions.defect' => 'restock', 'returns_money_text' => ' Вернём '])
        ->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(WarehouseSettings::class);
    $settings = app(WarehouseSettings::class);

    expect([$settings->returns_warn_days, $settings->returns_dispositions['defect'], $settings->returns_money_text])->toBe([14, 'restock', 'Вернём']);
});

it('warns after the configured number of days (RT-02)', function (): void {
    returnsOn(['returns_warn_days' => 14]);
    $order = soldOrder([[sellable(), 1, '100.00']]);
    $order->forceFill(['completed_at' => now()->subDays(20)])->save();

    $this->get('/admin/order-returns/create?order='.$order->id)->assertOk()->assertSee('С выполнения заказа прошло дней: 20');
});

it('lists only the positions that can still be returned, with plain inputs (RT-05)', function (): void {
    $order = soldOrder([[sellable(['sku' => 'DONE-1']), 1, '100.00'], [sellable(['sku' => 'LEFT-1']), 2, '100.00']]);
    returned($order, [0 => 1], user: $this->admin);

    $page = Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class);

    expect($page->get('data.lines'))->toHaveCount(1);
    $page->assertSee('LEFT-1')->assertDontSee('DONE-1')->assertSeeHtml('wire:model="data.lines.0.qty"')->assertDontSee('data-return-limit');
    $page->set('data.reason', 'defect');
    expect($page->get('data.lines.0.disposition'))->toBe('write_off');
});

it('says so when an order has more positions than one return takes (RT-05)', function (): void {
    $order = soldOrder(array_fill(0, ReturnService::MAX_LINES + 1, [null, 1, '1.00']));

    $page = Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class)->assertOk();

    expect($page->get('data.lines'))->toHaveCount(ReturnService::MAX_LINES);
    $page->assertSee(__('returns.form.too_many', ['max' => ReturnService::MAX_LINES, 'hidden' => 1]));
});

it('finds a position beyond the first of a long order and returns it (RT-05)', function (): void {
    $lines = array_fill(0, ReturnService::MAX_LINES, [null, 1, '1.00']);
    $lines[] = [sellable(['sku' => 'BEYOND-1']), 2, '100.00'];
    $order = soldOrder($lines);
    $item = $order->items()->where('sku', 'BEYOND-1')->sole();

    $page = Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class)->assertOk()->assertDontSee('BEYOND-1');
    $field = $page->instance()->form->getFlatFields(withHidden: true)['add_line'];

    expect($field->getSearchResults('beyond'))->toHaveKey($item->id)
        ->and($field->getSearchResults('no-such'))->toBe([]);

    $page->set('data.add_line', (string) $item->id);
    $index = array_key_last($page->get('data.lines'));

    expect($page->get("data.lines.{$index}.order_item_id"))->toBe($item->id);
    $page->assertSee('BEYOND-1')->set('data.reason', 'not_suitable')->set("data.lines.{$index}.qty", 2)->call('create')->assertHasNoFormErrors();

    expect(OrderReturn::query()->where('order_id', $order->id)->sole()->items()->sole()->order_item_id)->toBe($item->id);
});

it('offers no search when every position is in the form (RT-05)', function (): void {
    $order = soldOrder([[sellable(), 1, '100.00']]);

    Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class)->assertFormFieldHidden('add_line');
});

it('refuses to delete a draft that changed since the person saw it (RT-03)', function (): void {
    $order = soldOrder([[sellable(), 2, '100.00']]);
    $draft = draftReturn($order, [0 => 1], user: $this->admin);
    $view = Livewire::test(ViewOrderReturn::class, ['record' => $draft->id])->mountAction('deleteReturn');

    app(ReturnService::class)->update($draft->id, ['reason' => 'defect', 'lines' => [['order_item_id' => $order->items->first()->id, 'qty' => 2]]], $draft->version, $this->admin);
    $view->callMountedAction()->assertNotified();

    expect(OrderReturn::query()->find($draft->id))->not->toBeNull();

    Livewire::test(ViewOrderReturn::class, ['record' => $draft->id])->callAction('deleteReturn');
    expect(OrderReturn::query()->find($draft->id))->toBeNull();
});

it('names the reason when a bulk deletion meets an order with a posted return, without logging it (RT-21)', function (): void {
    $done = soldOrder([[sellable(), 2, '100.00']]);
    returned($done, [0 => 1], user: $this->admin);
    $other = soldOrder([[sellable(), 1, '100.00']]);
    Exceptions::fake();

    Livewire::test(ListOrders::class)
        ->callTableBulkAction('delete', [$done, $other]);

    // What the browser would pull, as Notification::assertNotified() reads it.
    app(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    expect($notifications->notifications->map(fn (Notification $notification): string => (string) $notification->getBody())->implode(' '))
        ->toContain(__('admin_orders.actions.delete_refused', ['count' => 1, 'reason' => __('returns.errors.order_has_posted')]));

    Exceptions::assertNothingReported();
    expect($done->fresh()->trashed())->toBeFalse()->and($other->fresh()->trashed())->toBeTrue();
});
