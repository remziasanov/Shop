<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/order_edit.php';

/*
 * RT-05, RT-06, NF-110: two posts of one order, and a post next to a checkout of the same product, in two processes.
 * SQLite ignores FOR UPDATE: MySQL only.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
    returnsOn();
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('posts only one of two returns that together exceed the sold quantity', function (): void {
    sales(['stock_tracking' => true]);
    $product = sellable(['stock_qty' => 0]);
    $order = soldOrder([[$product, 3, '100.00']]);
    $admin = returnAdmin();
    $first = draftReturn($order, [0 => 2], user: $admin);
    $second = draftReturn($order, [0 => 2], user: $admin);
    $version = (int) $order->fresh()->version;

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    postReturn($first, $admin);

    // The version the order has after the first posting, so only the quantity limit can refuse the second one.
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'return', (string) $second->id, (string) ($version + 1), (string) $second->version, (string) $admin->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(OrderItem::query()->where('order_id', $order->id)->value('returned_qty'))->toBe(2)
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(2)
        ->and(Order::query()->find($order->id)->returned_amount)->toBe('200.00');
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('posts a return while a checkout takes the same product, without losing either', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $product = sellable(['stock_qty' => 5]);
    $sold = soldOrder([[$product, 3, '100.00']]);
    $pending = variantOrder(OrderType::Order, $product, null, 2);
    $admin = returnAdmin();
    $return = draftReturn($sold, [0 => 3], user: $admin);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    postReturn($return, $admin);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'deduct', (string) $pending->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')->and(Product::query()->find($product->id)->stock_qty)->toBe(6);
    assertJournalContinuous($product);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
