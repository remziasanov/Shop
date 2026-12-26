<?php

declare(strict_types=1);

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Loyalty\LoyaltyAdjustments;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';

/**
 * NF-152: two PHP processes on one points account (MySQL only; SQLite ignores FOR UPDATE). The second waits for the
 * account row and works with what the first committed.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && $this->committedFixtures) {
        Artisan::call('migrate:fresh');
    }
});

/**
 * Commits the fixtures, runs `$parent` in an open transaction and the worker beside it.
 *
 * @param  list<int|string>  $arguments
 */
function racePoints(object $test, Closure $parent, string $action, int $id, array $arguments): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    $parent();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), $action, (string) $id, ...array_map(strval(...), $arguments)], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    return $child->getOutput().$child->getErrorOutput();
}

/** A guest cart (the worker signs the customer in) of one product wanting `$points`. */
function pointsCart(int $points): Cart
{
    $cart = cartWith(sellable(['base_price' => '1000.00']));
    $cart->forceFill(['points_to_spend' => $points])->save();

    return $cart;
}

beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    pointsOn();
});

it('lets only one of two checkouts spend the same points', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $second = pointsCart(100);
    $first = pointsCart(100);

    $output = racePoints($this, fn () => buy($customer, $first, 100, ['shownPoints' => 100]), 'points-checkout', $second->id, [100, $customer->id]);

    expect($output)->toBe('ROLLBACK CHANGED')
        ->and(Order::query()->count())->toBe(1)
        ->and(pointsAccount($customer)->balance)->toBe(0);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('refuses a checkout racing a manual removal of the points', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $admin = returnAdmin();
    $cart = pointsCart(100);

    $output = racePoints($this, fn () => app(LoyaltyAdjustments::class)->adjust($admin, $customer->id, -50, 'Параллельно'), 'points-checkout', $cart->id, [100, $customer->id]);

    expect($output)->toBe('ROLLBACK CHANGED')->and(pointsAccount($customer)->balance)->toBe(50);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('spends beside an accrual of the same account without a deadlock', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $order = buy($customer, cartWith(sellable(['base_price' => '2000.00'])));
    $cart = pointsCart(100);

    $output = racePoints($this, fn () => completeOrder($order, returnAdmin()), 'points-checkout', $cart->id, [100, $customer->id]);

    expect($output)->toBe('OK')->and(pointsAccount($customer)->balance)->toBe(0)->and(pointsAccount($customer)->pending)->toBe(100);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('posts a return beside a new spend of the same account', function (): void {
    returnsOn();
    $admin = returnAdmin();
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $order = completeOrder(buy($customer, cartWith(sellable(['base_price' => '1000.00'])), 40, ['shownPoints' => 40]), $admin);
    $return = draftReturn($order, [0 => 1], [], $admin)->refresh();
    $cart = pointsCart(60);

    $output = racePoints($this, fn () => buy($customer, $cart, 60, ['shownPoints' => 60]), 'return', $return->id, [$order->refresh()->version, $return->version, $admin->id]);

    expect($output)->toBe('OK')->and(pointsAccount($customer)->balance)->toBe(40)->and(pointsAccount($customer)->pending)->toBe(0);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');
