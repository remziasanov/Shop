<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Customers\Companies\CompanyMemberService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Orders\OrderService;
use App\Services\Returns\ReturnService;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/order_edit.php';
require_once __DIR__.'/../../Support/credit.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/returns.php';

/*
 * NF-180: the lock order of the B2B operations, with two real processes on MySQL (SQLite ignores FOR UPDATE). The second
 * process is started in the middle of the first operation, right after the query that takes its decisive lock. With a
 * wrong order one of the two is rolled back by InnoDB: the first one throws, the second one prints ROLLBACK.
 */

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

/** Ends the transaction of the test, so that the worker sees the fixtures and `afterCommit` works as on a server. */
function leaveTestTransaction(object $test): void
{
    DB::commit();
    $manager = new DatabaseTransactionsManager;
    DB::connection()->setTransactionManager($manager);
    app()->instance('db.transactions', $manager);
    $test->committedFixtures = true;
}

/**
 * Runs `$first` and, once its query on `$table` with a row lock has run, starts the worker and lets it get as far as it
 * can. Returns what the worker printed.
 *
 * @param  list<string>  $worker
 */
function inTheMiddleOf(Closure $first, string $table, array $worker): string
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), ...$worker], base_path());
    $process->setTimeout(60);
    $armed = true;

    DB::listen(function ($query) use (&$armed, $process, $table): void {
        if ($armed && str_contains($query->sql, 'from `'.$table.'`') && str_ends_with($query->sql, 'for update')) {
            $armed = false;
            $process->start();
            usleep(2_500_000);
        }
    });

    $first();
    expect($armed)->toBeFalse();
    $process->wait();

    return $process->getOutput();
}

/** A company with its manager and a buyer who has a cart for it. */
function companyWithBuyer(): array
{
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    companiesOn();
    $owner = makeCustomer();
    $buyer = makeCustomer();
    $company = companyOf($owner);
    $member = addMember($company, $buyer);
    $buyer->forceFill(['active_company_id' => $company->id])->save();
    $cart = companyCart($buyer->refresh(), sellable());

    return [$owner, $buyer, $company, $member, $cart];
}

it('removes a member while they check out, without a deadlock (CO-04, CO-08)', function (): void {
    [$owner, $buyer, $company, $member, $cart] = companyWithBuyer();
    leaveTestTransaction($this);

    $output = inTheMiddleOf(
        fn () => app(CompanyMemberService::class)->remove($owner, $company->id, $member->id),
        'customer_companies',
        ['company-checkout', (string) $cart->id, (string) $buyer->id],
    );

    expect($output)->toBe('READ CHANGED')->and(Order::query()->count())->toBe(0)->and($cart->refresh()->customer_company_id)->toBeNull();
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('erases the manager while a buyer checks out, without a deadlock (CO-10)', function (): void {
    [$owner, $buyer, , , $cart] = companyWithBuyer();
    leaveTestTransaction($this);

    $output = inTheMiddleOf(
        fn () => app(CustomerAnonymizer::class)->anonymize($owner),
        'customer_companies',
        ['company-checkout', (string) $cart->id, (string) $buyer->id],
    );

    expect($output)->toBe('READ CHANGED')->and(Order::query()->count())->toBe(0)->and($owner->refresh()->anonymized_at)->not->toBeNull();
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('erases a member while the manager removes them, without a deadlock (CO-10)', function (): void {
    companiesOn();
    $owner = makeCustomer();
    $buyer = makeCustomer();
    $company = companyOf($owner);
    $member = addMember($company, $buyer, CompanyRole::Buyer);
    leaveTestTransaction($this);

    $output = inTheMiddleOf(
        fn () => app(CompanyMemberService::class)->remove($owner, $company->id, $member->id),
        'customer_companies',
        ['points-anonymize', (string) $buyer->id],
    );

    expect($output)->toBe('OK')->and($buyer->refresh()->anonymized_at)->not->toBeNull()->and(memberOf($company, $buyer))->toBeNull();
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('grows a deferred order while another one is placed on the same account, without a deadlock (CR-04, CR-08)', function (string $owner): void {
    sales(['min_order_amount' => 0]);
    creditOn();
    $customer = makeCustomer();

    if ($owner === 'company') {
        companiesOn();
        $company = companyOf($customer);
        $account = creditAccount($company, '2000.00');
        $customer->forceFill(['active_company_id' => $company->id])->save();
    } else {
        $account = creditAccount($customer, '2000.00');
    }

    $order = editableOrder([[sellable(['base_price' => '600.00']), 1]], attributes: ['customer_id' => $customer->id]);
    $order->forceFill(['credit_account_id' => $account->id, 'credit_term_days' => 14, 'customer_company_id' => $company->id ?? null])->save();
    $cart = companyCart($customer->refresh(), sellable(['base_price' => '600.00']));
    User::factory()->admin()->create(['name' => 'Редактор']);
    leaveTestTransaction($this);

    $output = inTheMiddleOf(
        fn () => app(OrderService::class)->createFromCart($cart, creditCheckoutData()),
        'credit_accounts',
        ['points-edit', (string) $order->id, (string) $order->version, '2'],
    );

    expect($output)->toBe('OK')->and(Order::query()->where('credit_account_id', $account->id)->count())->toBe(2)
        ->and(creditFigures($account)->debt)->toBe(180000);
})->with(['customer', 'company'])->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('cancels a posted return while another order is placed on the same account, without a deadlock (RT-09, CR-08)', function (): void {
    sales(['min_order_amount' => 0]);
    returnsOn();
    creditOn();
    $customer = makeCustomer();
    $account = creditAccount($customer, '2000.00');
    $order = placeOnCredit($customer, sellable(['base_price' => '600.00']));
    $order->forceFill(['status' => OrderStatus::Completed, 'completed_at' => now()])->save();
    $return = returned($order->refresh(), [0 => 1]);
    $cart = companyCart($customer->refresh(), sellable(['base_price' => '600.00']));
    $cart->items()->where('qty', '>', 1)->delete();
    $poster = staffWith(['orders.view', 'returns.view', 'returns.post']);
    leaveTestTransaction($this);
    // A deadlock is retried (ATTEMPTS), so a rolled back attempt of either side is what tells it.
    $rolledBack = 0;
    Event::listen(TransactionRolledBack::class, function () use (&$rolledBack): void {
        $rolledBack++;
    });

    $output = inTheMiddleOf(
        fn () => app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->version, $poster),
        'order_returns',
        ['credit-checkout-traced', (string) $cart->id, (string) $customer->id],
    );

    expect($output)->toBe('OK')->and($rolledBack)->toBe(0)
        ->and(creditFigures($account)->debt)->toBe(120000);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('makes a manual order for a company wait for the removal of the member, then refuses it (CO-05, CO-08)', function (): void {
    [$owner, $buyer, $company, $member] = companyWithBuyer();
    manualOrders();
    $admin = User::factory()->admin()->create();
    $product = sellable();
    leaveTestTransaction($this);

    $output = inTheMiddleOf(
        fn () => app(CompanyMemberService::class)->remove($owner, $company->id, $member->id),
        'customer_companies',
        ['manual-company', (string) $admin->id, (string) $product->id, (string) $buyer->id, (string) $company->id],
    );

    expect($output)->toBe('REFUSED')->and(Order::query()->count())->toBe(0);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
