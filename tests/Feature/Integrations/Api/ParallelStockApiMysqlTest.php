<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\Integrations\Api\ApiStockWriter;
use App\Services\Integrations\Api\ApiWriteBudget;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
 * API-13, NF-180: an API stock write against a checkout of the same product in two processes on MySQL. Neither change is
 * lost: whoever comes second works on the committed result. See ParallelStockMysqlTest for the method.
 */

function apiStockWorker(string $action, int|string $id, string ...$extra): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), $action, (string) $id, ...$extra], base_path());
    $process->setTimeout(60);
    $process->start();

    return $process;
}

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('writes once for two requests with one Idempotency-Key at once (API-10, NF-180)', function (): void {
    sales(['stock_tracking' => true]);
    apiOn();
    // Already used this minute: neither request moves last_used_at, so only the key row can make the second one wait.
    [, $plain] = apiToken([ApiAbility::StockWrite], ['last_used_at' => now()]);
    $product = Product::factory()->create(['sku' => 'PAR-1', 'stock_qty' => 5]);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    $first = apiCall($this, 'PUT', 'stock', $plain, ['items' => [['sku' => 'PAR-1', 'stock' => 9]]], ['Idempotency-Key' => 'same-key']);
    $first->assertOk()->assertJsonPath('items.0.result', 'ok');

    // The child has its own cache, so the lock of «one write per token» does not hold it: the database does.
    $child = apiStockWorker('api-put', $plain, 'same-key', 'PAR-1', '9');
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    // The stored answer of the first request («ok»), not a second processing («unchanged»).
    expect($child->getOutput())->toBe('200 '.$first->getContent().' OK')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(9)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(DB::table('api_idempotency_keys')->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('makes an API write wait for a checkout and keeps both changes (API-07, NF-180)', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    apiOn();
    [$token] = apiToken([ApiAbility::StockWrite]);
    $product = Product::factory()->create(['sku' => 'PAR-1', 'stock_qty' => 5]);
    $order = variantOrder(OrderType::Order, $product, null, 2);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(StockService::class)->deductForOrder($order);

    $child = apiStockWorker('api-stock', $token->id, 'PAR-1', '10');
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(10)
        ->and(Order::query()->find($order->id)->stock_applied)->toBeTrue()
        // The write saw the figure left by the checkout, not the one before it.
        ->and(StockMovement::query()->orderBy('id')->get()->map(fn (StockMovement $m): array => [$m->stock_before, $m->stock_after])->all())
        ->toBe([[5, 3], [3, 10]]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('makes a checkout wait for an API write and deducts from the written value (API-07, NF-180)', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    apiOn();
    [$token] = apiToken([ApiAbility::StockWrite]);
    $product = Product::factory()->create(['sku' => 'PAR-1', 'stock_qty' => 1]);
    $order = variantOrder(OrderType::Order, $product, null, 2);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(ApiStockWriter::class)->write($token, [(object) ['sku' => 'PAR-1', 'stock' => 8]], new ApiWriteBudget);

    $child = apiStockWorker('deduct', $order->id);
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(6);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
