<?php

declare(strict_types=1);

use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/manual_order.php';

beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    pointsOn();
});

/** An order of two lines of 1 000 ₽ with `$points` spent, of a customer with 600 points. */
function editedPointsOrder(Customer $customer, int $points): Order
{
    givePoints($customer, 600);
    $cart = cartWith(sellable(['base_price' => '1000.00']), sellable(['base_price' => '1000.00']));
    $order = buy($customer, $cart, $points, ['shownPoints' => $points]);
    auth('customer')->logout();

    return $order;
}

it('saves the points of the editor form within the service limits (LP-17)', function (): void {
    $customer = Customer::factory()->create();
    $order = editedPointsOrder($customer, 200);
    $this->actingAs(User::factory()->admin()->create(), 'web');
    $page = fn () => Livewire::test(EditOrderContents::class, ['record' => $order->refresh()->getRouteKey()]);

    // Above 30 % of the goods: nothing is saved.
    $page()->assertFormSet(['points' => 200])->set('data.points', 601)->call('openPreview')->assertActionNotMounted('confirmSave');
    expect($order->refresh()->points_discount)->toBe('200.00')->and(pointsAccount($customer)->balance)->toBe(400);

    $page()->set('data.points', 500)->call('openPreview')->assertActionMounted('confirmSave')->callMountedAction()->assertHasNoActionErrors();
    expect($order->refresh()->points_discount)->toBe('500.00')->and($order->total)->toBe('1500.00')->and(pointsAccount($customer)->balance)->toBe(100);

    $page()->set('data.points', 0)->call('openPreview')->callMountedAction()->assertHasNoActionErrors();
    expect($order->refresh()->points_discount)->toBe('0.00')->and($order->total)->toBe('2000.00')->and(pointsAccount($customer)->balance)->toBe(600);
    expectSoundPoints($customer);
});

it('has no points field in the editor without the right (NF-149)', function (): void {
    $order = editedPointsOrder(Customer::factory()->create(), 200);
    $this->actingAs(staffWith(['orders.view', 'orders.update', 'orders.edit_items']), 'web');

    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])->assertFormFieldDoesNotExist('points');
});

it('spends the points typed in the manual order form, within the limit (LP-17)', function (): void {
    manualOrders();
    $customer = Customer::factory()->create(['name' => 'Анна', 'phone' => '+79005550011']);
    givePoints($customer, 500);
    $product = sellable(['base_price' => '1000.00']);
    $this->actingAs(User::factory()->manager()->create(), 'web');
    $page = Livewire::test(CreateOrder::class)
        ->set('data.customer_id', $customer->id)
        ->call('addProduct', $product->id.':0')
        ->fillForm(['delivery_method' => 'samovyvoz', 'consent' => true, 'consent_source' => 'messenger', 'points' => 301]);

    $page->call('save');
    expect(Order::query()->count())->toBe(0)->and(pointsAccount($customer)->balance)->toBe(500);

    $page->fillForm(['points' => 300])->call('save');
    $order = Order::query()->sole();
    expect($order->points_discount)->toBe('300.00')->and($order->total)->toBe('700.00')->and(pointsAccount($customer)->balance)->toBe(200);
    expectSoundPoints($customer);
});

it('keeps the points queries of an edit within the budget (NF-151)', function (): void {
    $customer = Customer::factory()->create();
    $order = editedPointsOrder($customer, 600);
    $admin = User::factory()->admin()->create();
    $count = function (Closure $change) use (&$order, $admin): int {
        $data = $change(EditData::fromOrder($order->refresh()->load('items')));
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OrderEditor::class)->apply($order->id, $order->version, $data, $admin);
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/(from|into|update) [`"]loyalty_/', $q['query']) === 1)->count();
    };

    // A line removed: the journal of the order, the account, the lots, the journal row, the account; one update a lot.
    expect($count(fn (EditData $data) => $data->with(['items' => [EditItem::fromItem($order->items->first(), 1)]])))->toBeLessThanOrEqual(5 + 1);
    // A bigger order takes nothing more: no points query at all.
    expect($count(fn (EditData $data) => $data->with(['items' => [EditItem::fromItem($order->items->first(), 2)]])))->toBe(0);
    // The staff member takes more: the figure of the preview, the account, the lots, the journal row, the account.
    expect($count(fn (EditData $data) => $data->with(['points' => 600])))->toBeLessThanOrEqual(5 + 1);
    expectSoundPoints($customer);
});
