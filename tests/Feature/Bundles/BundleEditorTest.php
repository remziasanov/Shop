<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\OrderChangeKind;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PriceSource;
use App\Enums\StockMovementReason;
use App\Exceptions\EditStockShortageException;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleEditor;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\EditPreviewPresenter;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderItemSearch;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    $this->admin = User::factory()->admin()->create();
});

/** An order of one spoon, the bundle not in it. */
function spoonOrder(Product $spoon): Order
{
    return app(OrderService::class)->createFromCart(bundleCartOf($spoon), checkoutData());
}

function bundleCartOf(Product ...$products): Cart
{
    $cart = Cart::factory()->create();

    foreach ($products as $product) {
        CartItem::factory()->forProduct($product->refresh())->create(['cart_id' => $cart->id]);
    }

    return $cart;
}

function editApply(Order $order, array $items, User $admin, array $changes = []): void
{
    $order->refresh()->load('items');
    app(OrderEditor::class)->apply($order->id, (int) $order->version, EditData::fromOrder($order)->with(['items' => $items] + $changes), $admin);
}

function amountsOf(Order $order): array
{
    return OrderItemComponent::query()->whereIn('order_item_id', $order->items()->pluck('id'))->orderBy('position')->pluck('amount')->all();
}

it('adds a bundle with its snapshot, takes the components and names them in the journal (BN-40, BN-41, BN-36)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $order = spoonOrder($spoon);
    $plain = $order->items->first();

    expect(app(OrderItemSearch::class)->options('Набор'))->toHaveKey($bundle->id.':0');

    editApply($order, [EditItem::fromItem($plain), new EditItem(null, $bundle->id, null, 2)], $this->admin);
    $line = $order->items()->where('is_bundle', true)->sole();

    expect($line->qty)->toBe(2)->and($line->stock_applied_qty)->toBe(2)->and($line->total)->toBe('4950.00')
        ->and($line->cost_price)->toBe('1540.00')
        ->and($line->components->pluck('qty')->all())->toBe([2, 4, 2])
        ->and($line->components->pluck('stock_applied_qty')->all())->toBe([2, 4, 2])
        ->and(array_sum(array_map(fn (string $a): int => (int) round($a * 100), amountsOf($order))))->toBe(495000)
        ->and([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([3, 3, 17]);

    $movement = StockMovement::query()->where('reason', StockMovementReason::OrderEdited)->where('product_id', $spoon->id)->sole();
    expect($movement->bundle_qty)->toBe(2)->and($movement->bundle_skus)->toBe('NABOR-KOFE');

    $log = OrderChange::query()->where('kind', OrderChangeKind::ItemAdded)->sole();
    expect($log->item_label)->toContain('Турка × 1', 'Кофе 250 г × 2')
        ->and(OrderChange::query()->where('kind', OrderChangeKind::Stock)->count())->toBe(1);
});

it('changes the quantity by the snapshot, not the current composition, and re-splits the shares (BN-40, BN-33)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData());
    $line = $order->items->first();
    // The composition of the catalog changes: the order does not follow.
    app(BundleEditor::class)->save($bundle->refresh(), [['unit' => 'p:'.$spoon->id, 'qty' => 3]], BundlePriceMode::Percent, '0');

    editApply($order, [EditItem::fromItem($line, 3)], $this->admin);
    $line->refresh();

    expect($line->total)->toBe('7425.00')->and($line->stock_applied_qty)->toBe(3)
        ->and($line->components->pluck('qty')->all())->toBe([3, 6, 3])
        ->and([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([2, 1, 17])
        ->and(array_sum(array_map(fn (string $a): int => (int) round($a * 100), amountsOf($order))))->toBe(742500);

    editApply($order, [EditItem::fromItem($line, 1)], $this->admin);

    expect([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([4, 5, 19]);
});

it('refuses a shortage naming the component and writes nothing (BN-41)', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData());

    expect(fn () => editApply($order, [EditItem::fromItem($order->items->first(), 4)], $this->admin))
        ->toThrow(EditStockShortageException::class, 'Кофе 250 г')
        ->and($coffee->refresh()->stock_qty)->toBe(5)
        ->and(OrderItemComponent::query()->sum('qty'))->toEqual(4);
});

it('prices a line by hand and keeps the shares exact; the price needs the right (BN-33, OE-11)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData());
    $line = $order->items->first();
    $price = new EditItem($line->id, null, null, 1, 200001);

    editApply($order, [$price], $this->admin);

    expect($line->refresh()->total)->toBe('2000.01')->and($line->price_source)->toBe(PriceSource::Manual)
        ->and(array_sum(array_map(fn (string $a): int => (int) round($a * 100), amountsOf($order))))->toBe(200001);
});

it('removes a line, gives the components back and drops the snapshot (BN-41)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle, $spoon), checkoutData());
    $plain = $order->items->firstWhere('is_bundle', false);

    editApply($order, [EditItem::fromItem($plain)], $this->admin);

    expect(OrderItemComponent::query()->count())->toBe(0)
        ->and([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([5, 7, 19]);
});

it('lets a line with a deleted component shrink but not grow (BN-40)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData());
    $line = $order->items->first();
    editApply($order, [EditItem::fromItem($line, 2)], $this->admin);
    $turka->refresh()->delete();

    expect(fn () => editApply($order, [EditItem::fromItem($line->refresh(), 3)], $this->admin))
        ->toThrow(SalesException::class, __('bundles.errors.editor_grow', ['bundle' => 'Набор для кофе', 'name' => 'Турка']));

    editApply($order, [EditItem::fromItem($line->refresh(), 1)], $this->admin);

    expect(Product::withTrashed()->find($turka->id)->stock_qty)->toBe(4);
});

it('refuses to add a bundle that cannot be sold, also with the switch off (BN-40, BN-01)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon, 'turka' => $turka] = coffeeSet();
    $order = spoonOrder($spoon);
    $add = [EditItem::fromItem($order->items->first()), new EditItem(null, $bundle->id, null, 1)];
    $message = __('bundles.errors.editor_unavailable', ['name' => 'Набор для кофе']);

    $turka->update(['is_active' => false]);
    expect(fn () => editApply($order, $add, $this->admin))->toThrow(SalesException::class, $message);
    $turka->update(['is_active' => true]);

    bundlesOn(['bundles_enabled' => false]);
    expect(fn () => editApply($order, $add, $this->admin))->toThrow(SalesException::class, $message)
        ->and(app(OrderItemSearch::class)->options('Набор'))->toBe([]);
});

it('keeps a code without the discounted flag off the added bundle and counts it when the setting is off (BN-21)', function (bool $counts): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    bundlesOn(['bundle_counts_as_discounted' => $counts]);
    PromoCode::factory()->create(['code' => 'SALE10', 'value' => '10', 'applies_to_discounted' => false]);
    $cart = bundleCartOf($spoon);
    $cart->forceFill(['promo_code' => 'SALE10'])->save();
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    editApply($order, [EditItem::fromItem($order->items->first()), new EditItem(null, $bundle->id, null, 1)], $this->admin);

    expect($order->items()->where('is_bundle', true)->sole()->promo_discount)->toBe($counts ? '0.00' : '247.50')
        ->and($order->refresh()->promo_discount)->toBe($counts ? '18.00' : '265.50');
})->with([true, false]);

it('previews the effect on every component and saves nothing (BN-41, OE-10)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData())->load('items');
    $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items->first(), 2)]]);
    $plan = app(OrderEditor::class)->preview($order->id, $data, $this->admin);
    $rows = app(EditPreviewPresenter::class)->present($plan, OrderType::Order)['rows'];

    expect($rows[0]['parts'])->toHaveCount(3)
        ->and($rows[0]['parts'][1])->toContain('Кофе 250 г × 4', __('order_edit.stock.deduct', ['qty' => 2]))
        ->and($turka->refresh()->stock_qty)->toBe(4)
        ->and(OrderItemComponent::query()->sum('qty'))->toEqual(4);
});

it('holds and releases the components of a reservation through the editor (BN-15, BN-41)', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createReservation($spoon->refresh(), reservationData(1));
    editApply($order, [EditItem::fromItem($order->items->first()), new EditItem(null, $bundle->id, null, 1)], $this->admin);

    expect($coffee->refresh()->reserved_qty)->toBe(2)->and($coffee->stock_qty)->toBe(7);

    app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Cancelled);

    expect($coffee->refresh()->reserved_qty)->toBe(0)->and($spoon->refresh()->reserved_qty)->toBe(0);
});

it('enters a manual order with a bundle (BN-40, DO-09)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    manualOrders();
    $order = app(OrderEditor::class)->createManual(manualData([manualItem($bundle, 2)]), $this->admin);
    $line = $order->items->first();

    expect($line->is_bundle)->toBeTrue()->and($line->components)->toHaveCount(3)->and($line->stock_applied_qty)->toBe(2)
        ->and($turka->refresh()->stock_qty)->toBe(3);
});

it('shows the composition in the editor form and adds a bundle from the search (BN-37, BN-40)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData());
    $this->actingAs($this->admin);

    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])
        ->assertSee('Турка × 1', false)
        ->call('addProduct', $spoon->id.':0')
        ->call('openPreview')
        ->callMountedAction();

    expect($order->items()->count())->toBe(2);
});

/** An order of the set and a spoon at today's prices, then a dearer cezve: the calculated price of the set follows. */
function repricedSetOrder(array $set, Closure $prepare): Order
{
    $cart = bundleCartOf($set['bundle'], $set['spoon']);
    $prepare($cart);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    $set['turka']->refresh()->update(['base_price' => '1500.00']);
    app(BundleAggregator::class)->refresh([$set['bundle']->id]);
    app()->forgetScopedInstances();

    expect((string) $set['bundle']->refresh()->final_price)->toBe('2664.00');

    return $order;
}

it('keeps a code off a discounted bundle line after a component price changed (BN-21)', function (): void {
    $set = coffeeSet();
    PromoCode::factory()->create(['code' => 'SALE5', 'value' => '5', 'applies_to_discounted' => false]);
    $order = repricedSetOrder($set, fn ($cart) => $cart->forceFill(['promo_code' => 'SALE5'])->save());
    $line = $order->items->firstWhere('is_bundle', true);
    $plain = $order->items->firstWhere('is_bundle', false);
    expect($line->promo_discount)->toBe('0.00');

    editApply($order, [EditItem::fromItem($line), EditItem::fromItem($plain, 3)], $this->admin);

    expect($line->refresh()->price)->toBe('2475.00')
        ->and($line->promo_discount)->toBe('0.00')
        ->and($plain->refresh()->promo_discount)->toBe('27.00')
        ->and($order->refresh()->promo_discount)->toBe('27.00');
});

it('keeps a rule without the discounted flag off a discounted bundle line after a component price changed (BN-21)', function (): void {
    $set = coffeeSet();
    discountsOn();
    discountRule(['value' => '10.00', 'applies_to_discounted' => false]);
    $order = repricedSetOrder($set, fn () => null);
    $line = $order->items->firstWhere('is_bundle', true);
    $plain = $order->items->firstWhere('is_bundle', false);
    expect($line->auto_discount)->toBe('0.00')->and($plain->auto_discount)->toBe('18.00');

    editApply($order, [EditItem::fromItem($line), EditItem::fromItem($plain, 3)], $this->admin);

    expect($line->refresh()->auto_discount)->toBe('0.00')
        ->and($plain->refresh()->auto_discount)->toBe('54.00');
});

it('splits the shares by the catalog prices again after a price of almost nothing (BN-33)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCartOf($bundle), checkoutData());
    $line = $order->items->first();

    editApply($order, [new EditItem($line->id, null, null, 1, 1)], $this->admin);
    editApply($order, [new EditItem($line->id, null, null, 1, 275000)], $this->admin);

    expect(amountsOf($order))->toBe(['1290.00', '1280.00', '180.00']);
});

it('reads the compositions of the order card in one query, whatever their number (NF-141)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'spoon' => $spoon] = coffeeSet();
    $more = [makeBundle([[$spoon, 2]]), makeBundle([[$spoon, 3]])];
    $this->actingAs($this->admin);
    $card = function (array $products): array {
        $order = app(OrderService::class)->createFromCart(bundleCartOf(...$products), checkoutData());
        $load = fn () => $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $load();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $load();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $reads = fn (array $queries): int => count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'order_item_components')));
    $plain = $card([$turka]);
    $one = $card([$bundle]);
    $three = $card([$bundle, ...$more]);

    expect($reads($plain))->toBe(0)
        ->and($reads($one))->toBe(1)
        ->and($reads($three))->toBe(1);
});
