<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Models\Product;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/order_edit.php';

/*
 * SJ-08, NF-110: a document operation and a checkout in two processes. The journal takes «before» from the locked rows,
 * so the chain stays whole. SQLite ignores FOR UPDATE: MySQL only.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('keeps the chain when a receipt and a checkout race for the same product', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $product = sellable(['stock_qty' => 5]);
    $order = variantOrder(OrderType::Order, $product, null, 2);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(StockService::class)->receive([new StockQuantity($product->id, null, 10)]);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'deduct', (string) $order->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(13)
        ->and(movements($product)->map(fn ($m): array => [$m->stock_before, $m->stock_after])->all())->toBe([[5, 15], [15, 13]]);
    assertJournalContinuous($product);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
