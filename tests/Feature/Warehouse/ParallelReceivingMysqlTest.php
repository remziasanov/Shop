<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Enums\StockDocumentType;
use App\Models\Product;
use App\Models\User;
use App\Services\Warehouse\DocumentNumberGenerator;
use App\Services\Warehouse\ReceivingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/order_edit.php';

/*
 * RC-06, NF-110: posting and a checkout, and two document numbers, in two processes. SQLite ignores FOR UPDATE: MySQL only.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
    warehouse(['receiving_enabled' => true]);
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('never gives one number twice to parallel documents', function (): void {
    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    $first = app(DocumentNumberGenerator::class)->next(StockDocumentType::Receipt);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'number', '0'], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($first)->toBe('ПР-000001')->and($child->getOutput())->toBe('ПР-000002OK');
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('posts a receipt while a checkout takes the same product, without losing either', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $product = sellable(['stock_qty' => 5]);
    $order = variantOrder(OrderType::Order, $product, null, 2);
    $user = User::factory()->admin()->create();
    $receipt = app(ReceivingService::class)->create([], [['product_id' => $product->id, 'qty' => 10]], $user);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(ReceivingService::class)->post($receipt->id, $receipt->fresh()->version, $user);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'deduct', (string) $order->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')->and(Product::query()->find($product->id)->stock_qty)->toBe(13);
    assertJournalContinuous($product);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('posts one receipt once when two people press «Провести» together (RC-06)', function (): void {
    sales(['stock_tracking' => true]);
    $product = sellable(['stock_qty' => 5]);
    $user = User::factory()->admin()->create();
    $receipt = app(ReceivingService::class)->create([], [['product_id' => $product->id, 'qty' => 10]], $user)->fresh();

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(ReceivingService::class)->post($receipt->id, $receipt->version, $user);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'post', (string) $receipt->id, (string) $receipt->version, (string) $user->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('CONFLICT')->and(Product::query()->find($product->id)->stock_qty)->toBe(15)
        ->and(movements($product))->toHaveCount(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
