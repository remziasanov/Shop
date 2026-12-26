<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Bundles\BundleEditor;
use App\Services\Cart\CartService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * NF-161: checkouts of bundles with a chosen variant in two PHP processes (MySQL only). The first keeps its transaction
 * open with the row locks; the second waits for it, and neither deadlocks.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

/** @param  array<int, int>  $choice */
function choiceRaceCart(array $set, array $choice = []): Cart
{
    $cart = Cart::factory()->create();
    app(CartService::class)->add($cart, $set['bundle']->refresh(), 1, null, $choice !== [] ? $choice : [$set['shirt']->id => $set['m']->id]);

    return $cart;
}

/**
 * Commits the fixtures, runs `$parent` in an open transaction and the checkout of `$cart` beside it; `$then` runs in the
 * same transaction once the checkout is waiting.
 */
function choiceRace(object $test, Closure $parent, Cart $cart, ?Closure $then = null): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    $parent();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'bundle-checkout', (string) $cart->id], base_path());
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

function choiceRaceSet(): array
{
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);

    return choiceSet([0, 1, 5]);
}

it('sells the last scarce variant once to two checkouts of a choosable bundle that chose it (NF-161)', function (): void {
    $set = choiceRaceSet();
    $first = choiceRaceCart($set);
    $second = choiceRaceCart($set);

    $output = choiceRace($this, fn () => app(OrderService::class)->createFromCart($first, checkoutData()), $second);

    // The second one waited, saw the sold out variant and created nothing.
    expect($output)->toEndWith('CHANGED')
        ->and(Order::query()->count())->toBe(1)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(0)
        ->and(ProductVariant::query()->find($set['l']->id)->stock_qty)->toBe(5)
        ->and(OrderItemComponent::query()->count())->toBe(2);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('lets two checkouts of one choosable bundle with different sizes both succeed (NF-161)', function (): void {
    $set = choiceRaceSet();
    $first = choiceRaceCart($set);
    $second = choiceRaceCart($set, [$set['shirt']->id => $set['l']->id]);

    $output = choiceRace($this, fn () => app(OrderService::class)->createFromCart($first, checkoutData()), $second);

    expect($output)->toBe('OK')
        ->and(Order::query()->count())->toBe(2)
        ->and(ProductVariant::query()->find($set['l']->id)->stock_qty)->toBe(4);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('does not deadlock an editor that changes the list while a checkout with that list arrives (D-329, NF-161)', function (): void {
    $set = choiceRaceSet();
    $cart = choiceRaceCart($set);
    $rows = [['unit' => 'p:'.$set['scarf']->id, 'qty' => 1], ['unit' => 'c:'.$set['shirt']->id, 'qty' => 1, 'choice' => 'list', 'variants' => [$set['m']->id, $set['l']->id]]];
    $editor = app(BundleEditor::class);

    $output = choiceRace(
        $this,
        fn () => $editor->lock($set['bundle']->id, $rows),
        $cart,
        fn () => $editor->save($set['bundle']->refresh(), $rows, BundlePriceMode::Percent, '10'),
    );

    // One rolled back attempt (the composition read before the lock was the old one), then the order with M.
    expect($output)->toBe('ROLLBACK OK')
        ->and(Order::query()->count())->toBe(1)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('lets a checkout wait for an editor save that adds the last scarce variant with a bundle (BN-67)', function (): void {
    $set = choiceRaceSet();
    $admin = User::factory()->admin()->create();
    $order = app(OrderService::class)->createFromCart(choiceRaceCart($set, [$set['shirt']->id => $set['l']->id]), checkoutData());
    $cart = choiceRaceCart($set);
    $data = EditData::fromOrder($order->load('items'));
    $data = $data->with(['items' => [...$data->items, new EditItem(null, $set['bundle']->id, null, 1, choice: [$set['shirt']->id => $set['m']->id])]]);

    $output = choiceRace($this, fn () => app(OrderEditor::class)->apply($order->id, (int) $order->version, $data, $admin), $cart);

    expect($output)->toEndWith('CHANGED')
        ->and(Order::query()->count())->toBe(1)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('lets a manual order of a choosable bundle wait for a checkout that takes the last of its variant (BN-67)', function (): void {
    $set = choiceRaceSet();
    manualOrders();
    $admin = User::factory()->admin()->create();
    $cart = choiceRaceCart($set);
    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(OrderService::class)->createFromCart($cart, checkoutData());
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'manual-bundle', (string) $admin->id,
        (string) $set['bundle']->id, (string) $set['shirt']->id, (string) $set['m']->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();
    DB::commit();
    $child->wait();

    expect($child->getOutput())->toEndWith('INSUFFICIENT')
        ->and(Order::query()->count())->toBe(1)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('refuses a checkout that waited while the choice was switched off (BN-56)', function (): void {
    $set = choiceRaceSet();
    $cart = choiceRaceCart($set);

    $output = choiceRace($this, fn () => Product::query()->whereKey($set['bundle']->id)->lockForUpdate()->first(), $cart, function (): void {
        $settings = app(CatalogSettings::class);
        $settings->bundle_choice_enabled = false;
        $settings->save();
    });

    expect($output)->toEndWith('CHANGED')
        ->and(Order::query()->count())->toBe(0)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('refuses a checkout that waited for the chosen variant to be switched off (BN-65)', function (): void {
    $set = choiceRaceSet();
    $cart = choiceRaceCart($set);

    $output = choiceRace($this, fn () => ProductVariant::query()->whereKey($set['m']->id)->update(['is_active' => false]), $cart);

    expect($output)->toEndWith('CHANGED')
        ->and(Order::query()->count())->toBe(0)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('sells the last variant once to a bundle and to a separate position of it (NF-161)', function (): void {
    $set = choiceRaceSet();
    $bundle = choiceRaceCart($set);
    $alone = Cart::factory()->create();
    app(CartService::class)->add($alone, $set['shirt']->refresh(), 1, $set['m']->id);

    $output = choiceRace($this, fn () => app(OrderService::class)->createFromCart($alone, checkoutData()), $bundle);

    expect($output)->toEndWith('CHANGED')
        ->and(Order::query()->count())->toBe(1)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(0)
        ->and(OrderItemComponent::query()->count())->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('takes a chosen variant and a separate one in opposite order without a deadlock (NF-161)', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    $set = choiceSet([0, 2, 2]);
    $with = function (string $chosen, string $alone) use ($set): Cart {
        $cart = choiceRaceCart($set, [$set['shirt']->id => $set[$chosen]->id]);
        app(CartService::class)->add($cart, $set['shirt']->refresh(), 1, $set[$alone]->id);

        return $cart;
    };
    $first = $with('m', 'l');
    $second = $with('l', 'm');

    $output = choiceRace($this, fn () => app(OrderService::class)->createFromCart($first, checkoutData()), $second);

    // No rolled back attempt: the child only waited.
    expect($output)->toBe('OK')
        ->and(Order::query()->count())->toBe(2)
        ->and(ProductVariant::query()->find($set['m']->id)->stock_qty)->toBe(0)
        ->and(ProductVariant::query()->find($set['l']->id)->stock_qty)->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
