<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItemComponent;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\User;
use App\Services\Bundles\BundleEditor;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Returns\ReturnService;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * NF-142: checkouts of bundles in two PHP processes (MySQL only; SQLite ignores FOR UPDATE). The first keeps its
 * transaction open with the row locks; the second waits for it, and neither deadlocks.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

function parallelCart(Product $product): Cart
{
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($product->refresh())->create(['cart_id' => $cart->id]);

    return $cart;
}

/**
 * Commits the fixtures, runs `$parent` in an open transaction and the checkout of `$cart` beside it; `$then` runs in the
 * same transaction once the checkout is waiting.
 */
function raceCheckout(object $test, Closure $parent, Cart $cart, ?Closure $then = null, string $action = 'checkout'): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    $parent();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), $action, (string) $cart->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();

    if ($then !== null) {
        $then();
    }

    DB::commit();
    $child->wait();

    return $child->getOutput();
}

function parallelFixtures(): array
{
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    bundlesOn();
    $turka = sellable(['name' => 'Турка', 'stock_qty' => 1]);
    $spoon = sellable(['name' => 'Ложка', 'stock_qty' => 5]);

    return [$turka, $spoon, makeBundle([[$turka, 1], [$spoon, 1]]), makeBundle([[$spoon, 1], [$turka, 1]])];
}

it('sells the last component once to two bundles composed in opposite order, without a deadlock', function (): void {
    [$turka, $spoon, $first, $second] = parallelFixtures();
    $cartA = parallelCart($first);
    $cartB = parallelCart($second);

    $output = raceCheckout($this, fn () => app(OrderService::class)->createFromCart($cartA, checkoutData()), $cartB);

    expect($output)->toBeIn(['CHANGED', 'INSUFFICIENT'])
        ->and(Order::query()->count())->toBe(1)
        ->and(Product::query()->find($turka->id)->stock_qty)->toBe(0)
        ->and(Product::query()->find($spoon->id)->stock_qty)->toBe(4);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('sells the last unit either alone or in a bundle', function (): void {
    [$turka, $spoon, $bundle] = parallelFixtures();
    $alone = parallelCart($turka);
    $set = parallelCart($bundle);

    $output = raceCheckout($this, fn () => app(OrderService::class)->createFromCart($alone, checkoutData()), $set);

    expect($output)->toBeIn(['CHANGED', 'INSUFFICIENT'])
        ->and(Order::query()->count())->toBe(1)
        ->and(Product::query()->find($turka->id)->stock_qty)->toBe(0)
        ->and(Product::query()->find($spoon->id)->stock_qty)->toBe(5)
        ->and(OrderItemComponent::query()->count())->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('creates the order by one whole composition when it is edited meanwhile (BN-34)', function (): void {
    [$turka, $spoon, $bundle] = parallelFixtures();
    $cart = parallelCart($bundle);

    $output = raceCheckout($this, fn () => app(BundleEditor::class)->save(
        $bundle->refresh(), [['unit' => 'p:'.$spoon->id, 'qty' => 3]], BundlePriceMode::Fixed, null,
    ), $cart);

    // The price of the bundle stays, so the new composition is bought: either whole, never a mix.
    expect($output)->toBeIn(['OK', 'CHANGED']);

    if ($output === 'OK') {
        expect(OrderItemComponent::query()->pluck('qty', 'product_id')->all())->toBe([$spoon->id => 3]);
    }

    expect(Product::query()->find($turka->id)->stock_qty)->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('does not deadlock an editor that has locked and a checkout that arrives before the rows are written (D-329, NF-142)', function (): void {
    [$turka, $spoon, $bundle] = parallelFixtures();
    $cart = parallelCart($bundle);
    $rows = [['unit' => 'p:'.$spoon->id, 'qty' => 2], ['unit' => 'p:'.$turka->id, 'qty' => 1]];
    $editor = app(BundleEditor::class);

    $output = raceCheckout(
        $this,
        fn () => $editor->lock($bundle->id, $rows),
        $cart,
        // The insert takes shared locks on the components: with the bundle row alone locked this would deadlock.
        fn () => $editor->save($bundle->refresh(), $rows, BundlePriceMode::Fixed, null),
        'bundle-checkout',
    );

    // One rolled back attempt: the composition read before the lock was the old one. A deadlock would add another.
    expect($output)->toBe('ROLLBACK OK')
        ->and(Order::query()->count())->toBe(1)
        ->and(OrderItemComponent::query()->pluck('qty', 'product_id')->all())->toBe([$spoon->id => 2, $turka->id => 1])
        ->and(Product::query()->find($spoon->id)->stock_qty)->toBe(3)
        ->and(Product::query()->find($turka->id)->stock_qty)->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

/** @return array{Product, Product, OrderReturn, User} a completed sale of the only turka, its return drafted */
function parallelReturnFixtures(): array
{
    [$turka, $spoon, $first] = parallelFixtures();
    returnsOn();
    $admin = returnAdmin();
    $orders = app(OrderService::class);
    $order = $orders->createFromCart(parallelCart($first), checkoutData());

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        $orders->changeStatus($order, $status);
    }

    $line = $order->items()->with('components')->sole();
    $return = app(ReturnService::class)->create($order->id, ['reason' => 'defect', 'lines' => array_values($line->components->map(
        fn (OrderItemComponent $part): array => ['order_item_id' => $line->id, 'order_item_component_id' => $part->id, 'qty' => $part->qty, 'disposition' => 'restock'],
    )->all())], $admin);

    return [$turka, $spoon, $return, $admin];
}

it('lets a checkout of a component wait for the return of a bundle that restores it', function (): void {
    [$turka, , $return, $admin] = parallelReturnFixtures();
    $cart = parallelCart($turka);

    $output = raceCheckout($this, fn () => postReturn($return, $admin), $cart);

    expect($output)->toStartWith('OK')
        ->and($turka->refresh()->stock_qty)->toBe(0)
        ->and(OrderItemComponent::query()->orderBy('position')->pluck('returned_qty')->all())->toBe([1, 1]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('lets the return of a bundle wait for a checkout that holds its components', function (): void {
    [$turka, $spoon, $return, $admin] = parallelReturnFixtures();
    $cart = parallelCart($spoon);
    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(OrderService::class)->createFromCart($cart, checkoutData());
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'return', (string) $return->id,
        (string) Order::query()->whereKey($return->order_id)->value('version'), (string) $return->version, (string) $admin->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();
    DB::commit();
    $child->wait();

    expect($child->getOutput())->toStartWith('OK')
        ->and($turka->refresh()->stock_qty)->toBe(1)
        ->and($spoon->refresh()->stock_qty)->toBe(4);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

/** @return array{Product, Product, Order, User} an order of one bundle of turka and spoon, two turkas left */
function parallelEditorFixtures(): array
{
    [$turka, $spoon, $first] = parallelFixtures();
    app(StockService::class)->setStock($turka->refresh(), 3);
    $admin = User::factory()->admin()->create(['name' => 'Редактор']);
    $order = app(OrderService::class)->createFromCart(parallelCart($first), checkoutData());

    return [$turka, $spoon, $order, $admin];
}

it('lets an editor save of a bundle line wait for a checkout of its components', function (): void {
    [$turka, $spoon, $order] = parallelEditorFixtures();
    $cart = parallelCart($turka);
    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(OrderService::class)->createFromCart($cart, checkoutData());
    // The bundle line goes from one to two: it needs one of the two turkas left, the checkout takes the other.
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'edit', (string) $order->id, (string) $order->version, '2'], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();
    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')
        ->and(Product::query()->find($turka->id)->stock_qty)->toBe(0)
        ->and(Product::query()->find($spoon->id)->stock_qty)->toBe(3)
        ->and(OrderItemComponent::query()->orderBy('position')->pluck('qty')->all())->toBe([2, 2]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('lets a checkout of a component wait for an editor save that takes the last of it', function (): void {
    [$turka, , $order, $admin] = parallelEditorFixtures();
    $cart = parallelCart($turka);
    $order->load('items');
    $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items->first(), 3)]]);

    $output = raceCheckout($this, fn () => app(OrderEditor::class)->apply($order->id, (int) $order->version, $data, $admin), $cart);

    expect($output)->toBeIn(['CHANGED', 'INSUFFICIENT'])
        ->and(Product::query()->find($turka->id)->stock_qty)->toBe(0)
        ->and(Order::query()->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');
