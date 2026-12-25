<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Services\Bundles\BundleEditor;
use App\Services\Orders\OrderService;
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

/** Commits the fixtures, runs `$parent` in an open transaction and the checkout of `$cart` beside it. */
function raceCheckout(object $test, Closure $parent, Cart $cart): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    $parent();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'checkout', (string) $cart->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();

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
