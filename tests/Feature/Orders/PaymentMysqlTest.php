<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/payments.php';

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * PS-12: two «Отметить оплаченным» at once (two PHP processes, two MySQL connections) give one payment.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('records one payment when two staff mark the same order at once', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    payments();
    $order = paidOrder('1000.00');
    $actor = User::factory()->admin()->create();
    $version = (int) $order->version;

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    ledger()->markPaid($order->id, $version, $actor);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'pay', (string) $order->id, (string) $version, (string) $actor->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    // The child waits for the order row locked by this transaction.
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('CONFLICT')
        ->and(OrderPayment::query()->count())->toBe(1)
        ->and(Order::query()->find($order->id)->paid_amount)->toBe('1000.00');
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
