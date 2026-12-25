<?php

declare(strict_types=1);

use App\Livewire\Storefront\CheckoutForm;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;

/*
 * NF-115, NF-118: with everything off the storefront, the registration, the cabinet and the checkout ask the database
 * nothing of TZ section 41.
 */

beforeEach(function (): void {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'min_order_amount' => 0]);
    resetFormGuard();
});

/** @return list<string> the queries of the callback */
function marketingQueriesOf(callable $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

function marketingStageQueries(array $queries): array
{
    return array_values(array_filter($queries, fn (string $sql): bool => preg_match('/marketing_|customer_segment|customer_stats|mailings|mail_templates/', $sql) === 1));
}

it('runs no query of the stage on the pages while everything is off', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $cart = cartWith($product);

    foreach (['/', '/product/'.$product->slug, '/cart', route('customer.register'), route('customer.login')] as $url) {
        $this->get($url)->assertOk();
        expect(marketingStageQueries(marketingQueriesOf(fn () => $this->get($url)->assertOk())))->toBe([], $url);
    }

    expect(marketingStageQueries(marketingQueriesOf(fn () => livewireWithCart(CheckoutForm::class, $cart))))->toBe([]);

    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);

    foreach ([route('account'), route('customer.notifications'), route('customer.profile')] as $url) {
        expect(marketingStageQueries(marketingQueriesOf(fn () => $this->get($url)->assertOk())))->toBe([], $url);
    }
});

it('costs registration and the cabinet the same number of queries with consent on (NF-118)', function (): void {
    $customer = Customer::factory()->create();
    $count = function (string $url): int {
        $this->get($url)->assertOk();

        return count(marketingQueriesOf(fn () => $this->get($url)->assertOk()));
    };

    $register = $count(route('customer.register'));
    signInCustomer($this, $customer);
    $cabinet = $count(route('customer.notifications'));

    marketingSettings();
    $this->get(route('customer.notifications'))->assertSee('data-marketing-block', false);
    expect($count(route('customer.notifications')))->toBe($cabinet);

    $this->flushSession();
    nextRequest();
    $this->get(route('customer.register'))->assertSee('data-marketing-consent', false);
    expect($count(route('customer.register')))->toBe($register);
});
