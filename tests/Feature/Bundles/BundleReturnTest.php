<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\ReturnState;
use App\Enums\StockMovementReason;
use App\Exceptions\ReturnException;
use App\Filament\Resources\OrderReturns\Pages\CreateOrderReturn;
use App\Mail\OrderReturnCustomerMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Services\Returns\ReturnService;
use Livewire\Livewire;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    returnsOn();
    $this->admin = returnAdmin();
});

/** @param  list<array{Product, int}>  $lines */
function soldBundleOrder(array $lines, ?string $code = null): Order
{
    $cart = Cart::factory()->create();

    foreach ($lines as [$product, $qty]) {
        CartItem::factory()->forProduct($product->refresh(), $qty)->create(['cart_id' => $cart->id]);
    }

    if ($code !== null) {
        $cart->forceFill(['promo_code' => $code])->save();
    }

    $orders = app(OrderService::class);
    $order = $orders->createFromCart($cart, checkoutData());

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        $orders->changeStatus($order, $status);
    }

    return $order->refresh();
}

/** @param  array<int, int>  $qty  by component position */
function returnParts(Order $order, array $qty, User $user, string $disposition = 'restock'): OrderReturn
{
    $line = $order->items()->with('components')->where('is_bundle', true)->sole();
    $lines = [];

    foreach ($qty as $position => $number) {
        $lines[] = ['order_item_id' => $line->id, 'order_item_component_id' => $line->components[$position]->id, 'qty' => $number, 'disposition' => $disposition];
    }

    return app(ReturnService::class)->create($order->id, ['reason' => 'defect', 'lines' => $lines], $user);
}

function cents(mixed $value): int
{
    return (int) round(((float) $value) * 100);
}

it('returns the components one by one, to the kopeck in the end (BN-42, BN-43, BN-44)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    PromoCode::factory()->create(['code' => 'SALE7', 'value' => '7', 'applies_to_discounted' => true, 'stackable_with_promotions' => true]);
    $order = soldBundleOrder([[$bundle, 2]], 'SALE7');
    $line = $order->items()->with('components')->sole();
    $net = cents($line->total) - cents($line->promo_discount) - cents($line->auto_discount);
    $post = fn (OrderReturn $return) => postReturn($return, $this->admin);

    $first = $post(returnParts($order, [1 => 3], $this->admin));

    expect($coffee->refresh()->stock_qty)->toBe(7 - 4 + 3)
        ->and($line->refresh()->returned_qty)->toBe(0)
        ->and($line->components->pluck('returned_qty')->all())->toBe([0, 3, 0])
        ->and($order->refresh()->return_state)->toBe(ReturnState::Partial)
        ->and($first->items->first()->cost_price)->toBe('400.00');

    $movement = StockMovement::query()->where('reason', StockMovementReason::CustomerReturn)->sole();
    expect($movement->bundle_qty)->toBe(3)->and($movement->bundle_skus)->toBe('NABOR-KOFE');

    $second = $post(returnParts($order, [0 => 2, 1 => 1, 2 => 2], $this->admin));

    expect(cents($first->refresh()->goods_amount) + cents($second->goods_amount))->toBe($net)
        ->and($line->refresh()->returned_qty)->toBe(2)
        ->and($order->refresh()->return_state)->toBe(ReturnState::Full)
        ->and([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([5, 7, 20]);

    app(ReturnService::class)->cancel($second->id, 'Ошибка', $second->version, $this->admin);

    expect($line->refresh()->returned_qty)->toBe(0)
        ->and($line->components()->pluck('returned_qty')->all())->toBe([0, 3, 0])
        ->and([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([3, 6, 18])
        ->and(StockMovement::query()->where('reason', StockMovementReason::ReturnCancelled)->where('product_id', $spoon->id)->sole()->bundle_qty)->toBe(2);
});

it('counts complete bundles and writes a component off without touching the stock (BN-44)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $order = soldBundleOrder([[$bundle, 2]]);

    postReturn(returnParts($order, [0 => 1, 1 => 2, 2 => 1], $this->admin, 'write_off'), $this->admin);

    expect($order->items()->sole()->returned_qty)->toBe(1)->and($turka->refresh()->stock_qty)->toBe(3);
});

it('returns a deleted component only as written off (BN-44)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $order = soldBundleOrder([[$bundle, 1]]);
    $turka->refresh()->delete();

    expect(fn () => returnParts($order, [0 => 1], $this->admin))->toThrow(ReturnException::class, __('returns.errors.gone_restock', ['name' => 'Набор для кофе → Турка']));

    expect(returnParts($order, [0 => 1], $this->admin, 'write_off')->items)->toHaveCount(1);
});

it('refuses a component of another line, a bundle line without one, too much and a duplicate', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $order = soldBundleOrder([[$bundle, 1], [$spoon, 1]]);
    $other = soldBundleOrder([[$bundle, 1]]);
    $line = $order->items()->with('components')->where('is_bundle', true)->sole();
    $plain = $order->items->firstWhere('is_bundle', false);
    $foreign = $other->items()->with('components')->sole()->components[0]->id;
    $create = fn (array $lines) => app(ReturnService::class)->create($order->id, ['reason' => 'defect', 'lines' => $lines], $this->admin);

    expect(fn () => $create([['order_item_id' => $line->id, 'qty' => 1]]))->toThrow(ReturnException::class, __('returns.errors.unit'))
        ->and(fn () => $create([['order_item_id' => $line->id, 'order_item_component_id' => $foreign, 'qty' => 1]]))->toThrow(ReturnException::class, __('returns.errors.unit'))
        ->and(fn () => $create([['order_item_id' => $plain->id, 'order_item_component_id' => $line->components[0]->id, 'qty' => 1]]))->toThrow(ReturnException::class, __('returns.errors.unit'))
        ->and(fn () => returnParts($order, [1 => 3], $this->admin))->toThrow(ReturnException::class)
        ->and(OrderReturn::query()->count())->toBe(0);
});

it('shows bundle parts in the form, the statement, the cabinet mail and the export (BN-45)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $order = soldBundleOrder([[$bundle, 1]]);
    $this->actingAs($this->admin);

    Livewire::withQueryParams(['order' => (string) $order->id])->test(CreateOrderReturn::class)
        ->assertSee(__('returns.fields.bundles'))
        ->assertSee('Набор для кофе → Кофе 250 г')
        ->set('data.reason', 'defect')
        ->set('data.lines.1.qty', 1)
        ->call('create')
        ->assertHasNoFormErrors();

    $return = postReturn(OrderReturn::query()->sole(), $this->admin);

    expect((new OrderReturnCustomerMail($order, $return, ''))->render())->toContain('Набор для кофе → Кофе 250 г')
        ->and($return->items->first()->titleText())->toBe('Набор для кофе → Кофе 250 г');

    $this->get(route('filament.admin.resources.order-returns.view', $return))->assertOk()->assertSee('Набор для кофе → Кофе 250 г');
});

it('returns bundle lines also with bundles switched off (BN-01)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $order = soldBundleOrder([[$bundle, 1]]);
    bundlesOn(['bundles_enabled' => false]);

    postReturn(returnParts($order, [0 => 1], $this->admin), $this->admin);

    expect($turka->refresh()->stock_qty)->toBe(5);
});

it('reports returned pieces under the bundle, marked and without a return rate (BN-45)', function (): void {
    reportSettings();
    ['bundle' => $bundle] = coffeeSet();
    $order = soldBundleOrder([[$bundle, 1]]);
    postReturn(returnParts($order, [1 => 2], $this->admin), $this->admin);
    $day = now()->format('Y-m-d');
    app(SalesReportBuilder::class)->recalculate($day);

    $rows = app(SalesReportQuery::class)->returnedProducts(ReportPeriod::make('custom', $day, $day));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['bundle'])->toBeTrue()
        ->and($rows[0]['name'])->toBe(__('reports.returns.in_bundles', ['name' => 'Набор для кофе']))
        ->and($rows[0]['returned'])->toBe(2);
});

it('splits a line priced back from one ruble by the catalog, so every component returns its share (BN-33, BN-43)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($bundle->refresh())->create(['cart_id' => $cart->id]);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    $line = $order->items->first();
    $price = function (int $kopecks) use ($order, $line): void {
        $order->refresh()->load('items');
        app(OrderEditor::class)->apply($order->id, (int) $order->version, EditData::fromOrder($order)->with(['items' => [new EditItem($line->id, null, null, 1, $kopecks)]]), $this->admin);
    };

    $price(100);
    $price(247500);

    expect($line->components()->pluck('amount')->all())->toBe(['1161.00', '1152.00', '162.00']);

    $orders = app(OrderService::class);

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        $orders->changeStatus($order->refresh(), $status);
    }

    $refunds = [];

    foreach ([0 => 1, 1 => 2, 2 => 1] as $position => $qty) {
        $refunds[] = postReturn(returnParts($order->refresh(), [$position => $qty], $this->admin), $this->admin)->goods_amount;
    }

    expect($refunds)->toBe(['1161.00', '1152.00', '162.00']);
});
