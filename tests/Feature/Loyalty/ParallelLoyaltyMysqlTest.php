<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\ReferralStatus;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Models\User;
use App\Services\Loyalty\LoyaltyAdjustments;
use App\Services\Orders\OrderService;
use App\Services\Users\AuditLogger;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';
require_once __DIR__.'/../../Support/referrals.php';
require_once __DIR__.'/../../Support/phone_verification.php';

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

/** A request of a friend one step before «Выполнен». */
function readyOrder(Customer $friend, User $admin): Order
{
    // The checkout's own IP: a shared one is a sign of review.
    $order = buy($friend, cartWith(sellable(['base_price' => '1500.00'])), 0, ['email' => $friend->email, 'phone' => (string) $friend->phone, 'ip' => (string) $friend->consent_ip]);

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready] as $status) {
        app(OrderService::class)->changeStatus($order, $status, $admin);
    }

    return $order->refresh();
}

it('pays two friends of one referrer at once without a deadlock and keeps the monthly limit (LP-43, NF-152)', function (): void {
    referralOn(['referral_monthly_limit' => 1]);
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $vera = verifiedCustomer();
    invite($anna, $boris);
    invite($anna, $vera);
    $first = readyOrder($boris, $admin);
    $second = readyOrder($vera, $admin);

    $output = racePoints($this, fn () => app(OrderService::class)->changeStatus($first, OrderStatus::Completed, $admin), 'complete', $second->id, [$admin->id]);

    expect($output)->toBe('OK')->and(pointsAccount($anna)->pending)->toBe(300)
        ->and((int) LoyaltyReferral::query()->sum('friend_points'))->toBe(600)
        ->and((int) LoyaltyReferral::query()->sum('referrer_points'))->toBe(300);
    expectSoundPoints($anna, $boris, $vera);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('pays crossing invitations A to B and C to A without a deadlock (NF-152)', function (): void {
    referralOn();
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $carl = verifiedCustomer();
    invite($anna, $boris);
    invite($carl, $anna);
    $first = readyOrder($boris, $admin);
    $second = readyOrder($anna, $admin);

    $output = racePoints($this, fn () => app(OrderService::class)->changeStatus($first, OrderStatus::Completed, $admin), 'complete', $second->id, [$admin->id]);

    expect($output)->toBe('OK')->and((int) LoyaltyReferral::query()->sum('referrer_points'))->toBe(600)
        ->and(pointsAccount($anna)->pending)->toBe(675);
    expectSoundPoints($anna, $boris, $carl);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

/**
 * The parent is a checkout that holds the account and only then does its work; the child gives points of the same
 * customer back. A journal or order lock taken by the child before the account would deadlock here (D-345).
 *
 * @param  list<int|string>  $arguments
 */
function raceHoldingAccount(object $test, Customer $customer, Closure $checkout, string $action, int $id, array $arguments): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    DB::table('loyalty_accounts')->where('customer_id', $customer->id)->lockForUpdate()->first();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), $action, (string) $id, ...array_map(strval(...), $arguments)], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(2_000_000);

    expect($child->isRunning())->toBeTrue();

    $checkout();
    DB::commit();
    $child->wait();

    return $child->getOutput().$child->getErrorOutput();
}

it('cancels an order beside a checkout of the same account without a deadlock', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $order = buy($customer, cartWith(sellable(['base_price' => '1000.00'])), 40, ['shownPoints' => 40]);
    $admin = returnAdmin();
    $cart = pointsCart(60);

    $output = raceHoldingAccount($this, $customer, fn () => buy($customer, $cart, 60, ['shownPoints' => 60]), 'points-cancel', $order->id, [$admin->id]);

    expect($output)->toBe('OK')->and(pointsAccount($customer)->balance)->toBe(40);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('reduces an order in the editor beside a checkout of the same account without a deadlock', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 1000);
    $cart = cartWith(sellable(['base_price' => '1000.00']));
    $cart->items()->update(['qty' => 3]);
    $order = buy($customer, $cart, 900, ['shownPoints' => 900]);
    User::factory()->admin()->create(['name' => 'Редактор']);
    $second = pointsCart(100);

    $output = raceHoldingAccount($this, $customer, fn () => buy($customer, $second, 100, ['shownPoints' => 100]), 'points-edit', $order->id, [$order->refresh()->version, 1]);

    // 300 of 900 stay on the order, 600 come back, 100 were spent beside it.
    expect($output)->toBe('OK')->and($order->refresh()->points_held)->toBe(300)->and(pointsAccount($customer)->balance)->toBe(600);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('posts a return of an order whose lapsed points a checkout is burning, without a deadlock', function (): void {
    returnsOn();
    pointsOn(['points_hold_days' => 0]);
    $admin = returnAdmin();
    $customer = Customer::factory()->create();
    // The accrual of the first order: a lot that carries its order.
    $order = completeOrder(buy($customer, cartWith(sellable(['base_price' => '2000.00']))), $admin);
    givePoints($customer, 100);
    DB::table('loyalty_lots')->where('order_id', $order->id)->update(['expires_at' => now()->subDay()]);
    $return = draftReturn($order, [0 => 1], [], $admin)->refresh();
    $cart = pointsCart(50);

    $output = raceHoldingAccount($this, $customer, fn () => buy($customer, $cart, 50, ['shownPoints' => 50]), 'points-return', $return->id, [$order->refresh()->version, $return->version, $admin->id]);

    expect($output)->toBe('OK')->and(pointsAccount($customer)->balance)->toBe(0)->and(pointsAccount($customer)->debt)->toBe(50);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('burns lapsed points beside a checkout of the same account', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    givePoints($customer, 30);
    DB::table('loyalty_lots')->where('amount', 100)->update(['expires_at' => now()->subDay()]);
    $cart = pointsCart(30);

    $output = raceHoldingAccount($this, $customer, fn () => buy($customer, $cart, 30, ['shownPoints' => 30]), 'points-loyalty', 0, []);

    expect($output)->toBe('OK')->and(pointsAccount($customer)->balance)->toBe(0)
        ->and((int) DB::table('loyalty_transactions')->where('kind', 'expire')->sum('points'))->toBe(-100);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('anonymizes a customer whose account a points operation holds, retrying the deadlock', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);

    $output = raceHoldingAccount($this, $customer, function () use ($customer): void {
        // A heavier transaction: MySQL rolls back the anonymization, not this one.
        foreach (range(1, 200) as $i) {
            app(AuditLogger::class)->record(AuditAction::LoyaltySettingsChanged);
        }

        // The journal row takes the foreign-key lock of the customer, whom the anonymization holds.
        givePoints($customer, 10);
    }, 'points-anonymize', $customer->id, []);

    expect($output)->toBe('ROLLBACK OK')
        ->and($customer->refresh()->anonymized_at)->not->toBeNull()
        ->and(pointsAccount($customer)->balance)->toBe(0);
    expectSoundPoints($customer);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

/**
 * The parent is the completion of a friend's first order, holding the referrer's account as `ReferralRewards::lock()`
 * does; the child posts or cancels a return of the referrer's own order, which has no invitation and waits for that
 * account. A locking read over `loyalty_referrals.order_id` in the child would lock the gap of the index the parent
 * writes into: a deadlock, hidden by the retry.
 */
it('completes a first order beside a return and a return cancel on the referrer account without a deadlock (NF-152)', function (string $case): void {
    returnsOn();
    referralOn(['referral_restore_on_return_cancel' => true]);
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    // An invitation with an order, so the index of `order_id` has an entry before the gap.
    $galina = verifiedCustomer();
    invite($anna, $galina);
    friendOrder($galina, '1500.00', ['ip' => (string) $galina->consent_ip]);
    $own = completeOrder(buy($anna, cartWith(sellable(['base_price' => '1000.00'])), 0, ['email' => $anna->email, 'ip' => (string) $anna->consent_ip]), $admin);
    $return = $case === 'return' ? draftReturn($own, [0 => 1], [], $admin)->refresh() : returned($own, [0 => 1], [], $admin)->refresh();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    $first = readyOrder($boris, $admin);
    $rollbacks = 0;
    Event::listen(TransactionRolledBack::class, function () use (&$rollbacks): void {
        $rollbacks++;
    });

    $arguments = $case === 'return' ? [$own->refresh()->version, $return->version, $admin->id] : [$return->version, $admin->id];
    $output = raceHoldingAccount($this, $anna, fn () => app(OrderService::class)->changeStatus($first, OrderStatus::Completed, $admin),
        $case === 'return' ? 'points-return' : 'points-return-cancel', $return->id, $arguments);

    expect($output)->toBe('OK')->and($rollbacks)->toBe(0)
        ->and(LoyaltyReferral::query()->where('friend_id', $boris->id)->value('status'))->toBe(ReferralStatus::Qualified)
        ->and(LoyaltyReferral::query()->where('friend_id', $galina->id)->value('status'))->toBe(ReferralStatus::Qualified);
    expectSoundPoints($anna, $boris, $galina);
})->with(['return', 'cancel'])->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

/**
 * Two friends of a referrer who never had points complete their first orders at once. The parent stands where a
 * completion stands after its locking read of the referrer's account: had the account not been made at binding, that
 * read would lock a gap, and the two inserts of the account would deadlock (review of PR #106, N1).
 */
it('completes first orders of two friends of a referrer without points at once without a deadlock (NF-152)', function (): void {
    referralOn();
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $vera = verifiedCustomer();
    invite($anna, $boris);
    invite($anna, $vera);
    $first = readyOrder($boris, $admin);
    $second = readyOrder($vera, $admin);
    $rollbacks = 0;
    Event::listen(TransactionRolledBack::class, function () use (&$rollbacks): void {
        $rollbacks++;
    });

    $output = raceHoldingAccount($this, $anna, fn () => app(OrderService::class)->changeStatus($first, OrderStatus::Completed, $admin),
        'complete', $second->id, [$admin->id]);

    expect($output)->toBe('OK')->and($rollbacks)->toBe(0)
        ->and((int) LoyaltyReferral::query()->sum('referrer_points'))->toBe(600)
        ->and(pointsAccount($anna)->pending)->toBe(600);
    expectSoundPoints($anna, $boris, $vera);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');
