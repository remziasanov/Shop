<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/webhooks.php';
require_once __DIR__.'/../../Support/contracts.php';

use App\Enums\OrderStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\CustomerGroup;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Access\ViewerContext;
use App\Services\Integrations\Webhooks\OrderWebhooks;
use App\Services\Integrations\Webhooks\WebhookEndpointIndex;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * NF-176, the query budget of stage 36. The figures counted elsewhere are not repeated here:
 *
 * - everything off (storefront, cabinet, cart, checkout, status change, stock write, admin pages):
 *   NothingChangedTest (the snapshot of main);
 * - webhooks: the status change and `order.updated` new, replaced and unchanged (Webhooks/OrderEventsTest), the cold
 *   and warm address list there; the one upsert of the stock marks and nothing while off (Webhooks/StockTest); the
 *   20 seconds of queue time a minute (Webhooks/BreakerTest);
 * - rules on with no active rule of the event (Automation/OffStateTest);
 * - the API: the token check (Api/AuthenticationTest), a page of orders (Api/OrdersTest), a stock write, which costs
 *   setStock() plus the lock of the pre-checks per row (Api/StockTest, D-413);
 * - the catalog and the cart without a price list, and the switch off (B2b/ContractPrices/StorefrontTest);
 * - quick order, 6 queries for 200 lines, 7 with a price list (B2b/QuickOrder/ResolverTest, D-416);
 * - companies on the cart (B2b/Companies/CabinetTest);
 * - deferred payment off at the checkout (B2b/Credit/OffStateTest).
 *
 * This file holds the rest.
 */

beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
});

/**
 * The SQL of everything `$action` runs.
 *
 * @return list<string>
 */
function sqlOf(Closure $action): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $action();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

/** @param list<string> $queries */
function countSql(array $queries, string $needle): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, $needle)));
}

it('reads the parts of a bundle with one query more (NF-176)', function (): void {
    webhooksOn();
    webhookEndpoint([WebhookEvent::OrderUpdated]);
    $plain = newOrder();
    $bundle = newOrder();
    $item = OrderItem::query()->where('order_id', $bundle->id)->firstOrFail();
    $item->forceFill(['is_bundle' => true])->save();
    app(WebhookEndpointIndex::class)->all();

    $cost = fn ($order): int => count(sqlOf(fn () => app(OrderWebhooks::class)->publish(WebhookEvent::OrderUpdated, $order)));

    // The order, its lines (2); the parts (1); the waiting one, the queue limit, the message (the job is faked).
    expect($cost($bundle))->toBe($cost($plain) + 1);
});

it('costs 6 queries per address when the waiting order.updated was already tried (NF-176, WH-03)', function (): void {
    // The real database queue, so that the insert of the job is counted.
    config(['queue.default' => 'database']);
    $realQueue = app('queue');
    webhooksOn();
    Queue::swap($realQueue);
    webhookEndpoint([WebhookEvent::OrderUpdated]);
    $order = newOrder();
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, User::factory()->admin()->create());
    app(OrderWebhooks::class)->publish(WebhookEvent::OrderUpdated, $order);
    WebhookDelivery::query()->where('event', 'order.updated')->update(['attempts' => 1]);
    app(WebhookEndpointIndex::class)->all();
    $this->travel(1)->seconds();

    $queries = sqlOf(fn () => app(OrderWebhooks::class)->publish(WebhookEvent::OrderUpdated, $order));

    // Two reads of the order; per address: the lookup, the update that replaces nothing, the cancelling, the erasing
    // of the contacts, the new message and its job.
    expect($queries)->toHaveCount(2 + 6)
        ->and(WebhookDelivery::query()->where('status', WebhookDeliveryStatus::Cancelled->value)->count())->toBe(1);
});

it('reads a price list once per price load, and never for a viewer without one (NF-176, CP-01, D-416)', function (): void {
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    contractsOn();
    $group = CustomerGroup::factory()->create();
    $product = sellable(['slug' => 'budget']);
    $with = makeCustomer(['customer_group_id' => $group->id]);
    $without = makeCustomer(['customer_group_id' => $group->id]);
    contractList([[$product, 1, '512.34']], $with);
    $this->withSession([]);

    $figures = function (object $customer) use ($product): array {
        Auth::forgetGuards();
        signInCustomer($this, $customer);
        app(ViewerContext::class)->beginRequest();
        $this->post('/cart/add', ['product_id' => $product->id, 'qty' => 1]);
        $result = [];

        foreach (['/product/budget', '/cart', '/checkout', '/'] as $url) {
            // The second visit: the version keys and settings are warm.
            $this->get($url)->assertOk();
            app(ViewerContext::class)->beginRequest();
            $result[$url] = countSql(sqlOf(fn () => $this->get($url)->assertOk()), 'price_list');
        }

        return $result;
    };

    // The checkout counts its summary twice; the home page takes a cached block (D-416, item 9).
    expect($figures($with))->toBe(['/product/budget' => 1, '/cart' => 1, '/checkout' => 2, '/' => 1])
        ->and($figures($without))->toBe(['/product/budget' => 0, '/cart' => 0, '/checkout' => 0, '/' => 0]);
});

it('reads the memberships of companies only for a member (NF-176, CO-02)', function (): void {
    companiesOn();
    sales(['min_order_amount' => 0]);
    $owner = makeCustomer();
    $member = makeCustomer();
    $stranger = makeCustomer();
    addMember(companyOf($owner), $member);
    $product = sellable(['slug' => 'budget']);

    $figures = function (object $customer) use ($product): array {
        $result = [];
        $cart = companyCart($customer->refresh(), $product);

        foreach (['/product/budget', '/cart', '/checkout', '/'] as $url) {
            Auth::forgetGuards();
            signInCustomer($this, $customer);
            $this->withCookie('cart', $cart->token);
            $this->get($url)->assertOk();
            Auth::forgetGuards();
            app(ViewerContext::class)->beginRequest();
            $result[$url] = countSql(sqlOf(fn () => $this->get($url)->assertOk()), 'company_members');
        }

        return $result;
    };

    expect($figures($stranger))->toBe(['/product/budget' => 0, '/cart' => 0, '/checkout' => 0, '/' => 0])
        ->and($figures($member))->toBe(['/product/budget' => 1, '/cart' => 1, '/checkout' => 1, '/' => 1]);
});

it('counts the debt with one query at the payment step and in the cabinet, with none elsewhere (NF-176, CR-04)', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
    sales(['min_order_amount' => 0]);
    $customer = makeCustomer();
    creditAccount($customer);
    $product = sellable(['slug' => 'budget']);
    placeOnCredit($customer->refresh(), $product);
    $cart = companyCart($customer->refresh(), $product);
    $debt = fn (array $queries): int => countSql($queries, 'AS overdue');

    $checkout = sqlOf(fn () => livewireWithCart(CheckoutForm::class, $cart));
    expect($debt($checkout))->toBe(1)->and(countSql($checkout, 'credit_accounts'))->toBe(1);

    $figures = [];

    foreach (['/account', '/account/credit', '/product/budget', '/cart', '/', '/account/orders'] as $url) {
        Auth::forgetGuards();
        signInCustomer($this, $customer->refresh());
        $this->withCookie('cart', $cart->token);
        $this->get($url)->assertOk();
        Auth::forgetGuards();
        app(ViewerContext::class)->beginRequest();
        $figures[$url] = $debt(sqlOf(fn () => $this->get($url)->assertOk()));
    }

    expect($figures)->toBe(['/account' => 0, '/account/credit' => 1, '/product/budget' => 0, '/cart' => 0, '/' => 0, '/account/orders' => 0]);
});
