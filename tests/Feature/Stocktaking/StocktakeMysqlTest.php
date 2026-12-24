<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Enums\StocktakeStatus;
use App\Models\Product;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Stock\StockService;
use App\Services\Warehouse\StocktakeService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * NF-110 on two real connections (SQLite ignores FOR UPDATE).
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('adds the difference to the stock a concurrent checkout leaves (IV-09)', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    stocktaking();
    $admin = User::factory()->admin()->create();
    $product = sellable(['stock_qty' => 10]);
    $stocktake = startStocktake($admin);
    count_($stocktake, $product, 8, $admin);
    $order = variantOrder(OrderType::Order, $product, null, 3);

    DB::commit();
    $this->committedFixtures = true;

    // The checkout is in flight; the posting waits for the product lock and works on the committed figure.
    DB::beginTransaction();
    app(StockService::class)->deductForOrder($order);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'stocktake-post', (string) $stocktake->id, (string) $admin->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(5)
        ->and(Stocktake::query()->find($stocktake->id)->status)->toBe(StocktakeStatus::Posted);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('posts a document once when two requests race for it (IV-10)', function (): void {
    sales(['stock_tracking' => true]);
    stocktaking();
    $admin = User::factory()->admin()->create();
    $product = sellable(['stock_qty' => 10]);
    $stocktake = startStocktake($admin);
    count_($stocktake, $product, 12, $admin);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(StocktakeService::class)->post($stocktake, $admin);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'stocktake-post', (string) $stocktake->id, (string) $admin->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(12);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
