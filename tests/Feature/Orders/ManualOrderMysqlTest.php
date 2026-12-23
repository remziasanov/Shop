<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * DO-13 under real concurrency (two PHP processes, two MySQL connections): two manual orders on the last unit, one is
 * refused and the stock is taken once.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('lets only one of two parallel manual orders take the last unit (DO-09)', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    manualOrders();
    $product = sellable(['stock_qty' => 1]);
    $actor = User::factory()->admin()->create();

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    createManual(manualData([manualItem($product)]), $actor);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'manual', (string) $actor->id, (string) $product->id, '1'], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    // The child waits for the product row locked by this transaction.
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('INSUFFICIENT')
        ->and(Order::query()->count())->toBe(1)
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
