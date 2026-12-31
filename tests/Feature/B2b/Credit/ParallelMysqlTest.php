<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\StockDocumentStatus;
use App\Models\CreditAccount;
use App\Models\Order;
use App\Services\B2b\Credit\CreditService;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../../Support/returns.php';
require_once __DIR__.'/../../../Support/credit.php';

/*
 * NF-180: real parallelism (two processes, two MySQL connections). SQLite ignores FOR UPDATE, so these run on MySQL
 * only. The test process plays the first request and keeps its transaction open; the child has to wait and then counts
 * the committed debt.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

function creditWorker(string ...$arguments): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), ...$arguments], base_path());
    $process->setTimeout(60);
    $process->start();

    return $process;
}

it('never lets two orders at the limit edge exceed it together (CR-04)', function (): void {
    // Two members of one company: two carts, one account.
    companiesOn();
    creditOn();
    $first = makeCustomer();
    $second = makeCustomer(['email' => 'second@example.com']);
    $company = companyOf($first);
    addMember($company, $second);
    $account = creditAccount($company, '1000.00');

    foreach ([$first, $second] as $member) {
        $member->forceFill(['active_company_id' => $company->id])->save();
    }

    $mine = companyCart($first->refresh(), sellable(['base_price' => '600.00']));
    // Another product, so only the account is shared (the company rows are locked in share mode).
    $theirs = cartWith(sellable(['base_price' => '600.00']));
    $theirs->forceFill(['customer_id' => $second->id, 'customer_company_id' => $company->id])->save();
    actingCustomer($first);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(OrderService::class)->createFromCart($mine, creditCheckoutData());

    $child = creditWorker('credit-checkout', (string) $theirs->id, (string) $second->id);
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(Order::query()->where('credit_account_id', $account->id)->count())->toBe(1)
        ->and(creditFigures($account)->debt)->toBe(60000);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('never lets a switch to deferred payment and a new order exceed the limit together (CR-08)', function (): void {
    creditOn();
    $customer = makeCustomer();
    $account = creditAccount($customer, '1000.00');
    $order = editableOrder([[sellable(['base_price' => '600.00']), 1]], attributes: ['customer_id' => $customer->id]);
    $cart = companyCart($customer, sellable(['base_price' => '600.00']));
    $editor = staffWith(['orders.view', 'orders.update', 'orders.edit_items']);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(OrderService::class)->createFromCart($cart, creditCheckoutData());

    $child = creditWorker('credit-switch', (string) $order->id, (string) $editor->id);
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and($order->refresh()->credit_account_id)->toBeNull()
        ->and(app(CreditService::class)->figures($account)->debt)->toBe(60000);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

/*
 * The two cases above would pass even without the lock of the account: the locking read of the debt also waits for an
 * order the first request has already written. Here the first request holds only the account and writes its order after
 * the second one has started. Without the lock of the account in the check these cases fail, either on the expected
 * refusal and debt or on a MySQL deadlock (1213) at the order the first request inserts.
 */
it('counts the debt only after the lock of the account, at the checkout and in the editor (CR-04, CR-08, NF-180)', function (string $path): void {
    creditOn();
    $customer = makeCustomer();
    $account = creditAccount($customer, '1000.00');
    $product = sellable(['base_price' => '600.00']);
    $editable = editableOrder([[$product, 1]], attributes: ['customer_id' => $customer->id]);
    $cart = companyCart($customer, sellable(['base_price' => '600.00']));
    $editor = staffWith(['orders.view', 'orders.update', 'orders.edit_items']);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    CreditAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

    $child = $path === 'checkout'
        ? creditWorker('credit-checkout', (string) $cart->id, (string) $customer->id)
        : creditWorker('credit-switch', (string) $editable->id, (string) $editor->id);
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    Order::factory()->create(['total' => '600.00', 'items_total' => '600.00'])
        ->forceFill(['credit_account_id' => $account->id, 'credit_term_days' => 14, 'payment_due_at' => now()->addDays(14)])->save();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(creditFigures($account)->debt)->toBe(60000);
})->with(['checkout', 'editor'])->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('counts the debt after the lock of the account when a posted return is cancelled (RT-09, CR-08, NF-180)', function (): void {
    returnsOn();
    creditOn();
    $customer = makeCustomer();
    $account = creditAccount($customer, '1000.00');
    $order = placeOnCredit($customer, sellable(['base_price' => '600.00']));
    $order->forceFill(['status' => OrderStatus::Completed, 'completed_at' => now()])->save();
    $return = returned($order->refresh(), [0 => 1]);
    $poster = staffWith(['orders.view', 'returns.view', 'returns.post']);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    CreditAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

    $child = creditWorker('points-return-cancel', (string) $return->id, (string) $return->version, (string) $poster->id);
    usleep(2_000_000);
    expect($child->isRunning())->toBeTrue();

    Order::factory()->create(['total' => '900.00', 'items_total' => '900.00'])
        ->forceFill(['credit_account_id' => $account->id, 'credit_term_days' => 14, 'payment_due_at' => now()->addDays(14)])->save();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toContain('REFUSED')
        ->and($return->refresh()->status)->toBe(StockDocumentStatus::Posted)
        ->and(creditFigures($account)->debt)->toBe(90000);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
