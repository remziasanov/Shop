<?php

declare(strict_types=1);

use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Jobs\RunAutomationRule;
use App\Mail\AutomationNoticeMail;
use App\Models\AutomationRun;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Models\WholesaleApplication;
use App\Services\Automation\AutomationContext;
use App\Services\Automation\AutomationDispatcher;
use App\Services\Customers\WholesaleApplicationService;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderTimeline;
use App\Services\Stock\StockService;
use App\Services\Stock\StockWatch;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/order_edit.php';

beforeEach(function (): void {
    notif();
    automationOn();
    Mail::fake();
});

function automationCheckout(string $price = '30000.00', int $qty = 2): Order
{
    $cart = cartWith(sellable(['base_price' => $price]));
    $cart->items()->update(['qty' => $qty]);

    return app(OrderService::class)->createFromCart($cart, checkoutData());
}

$mail = [['type' => 'notify_email', 'to' => 'shop']];

it('fires on a new request, once, also when the job or the event repeats (AR-05)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, $mail);
    $order = automationCheckout();

    app()->call([new RunAutomationRule($rule->id, 'order_created', 'order', $order->id, 'created'), 'handle']);
    app(AutomationDispatcher::class)->orderCreated($order);

    Mail::assertSent(AutomationNoticeMail::class, 1);
    expect(AutomationRun::query()->count())->toBe(1)
        ->and(runOf($rule)->result)->toBe(AutomationRunResult::Done)
        ->and($rule->refresh()->fired_count)->toBe(1)
        ->and($rule->last_fired_at)->not->toBeNull();
});

it('does not fire on a request that was cancelled before the job ran (AR-05)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, $mail);
    Queue::fake([RunAutomationRule::class]);
    $order = automationCheckout();
    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, User::factory()->admin()->create());

    app()->call([Queue::pushed(RunAutomationRule::class)->first(), 'handle']);

    Mail::assertNotSent(AutomationNoticeMail::class);
    expect(runOf($rule)->result)->toBe(AutomationRunResult::Skipped)
        ->and(runOf($rule)->results)->toMatchArray(['reason' => 'conditions', 'failed' => ['status']])
        ->and($rule->refresh()->fired_count)->toBe(0);
});

it('checks the conditions of the request (AR-03)', function (array $conditions, bool $matches) use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, $mail, $conditions);
    $order = automationCheckout();

    expect(runOf($rule, $order->id)->result)->toBe($matches ? AutomationRunResult::Done : AutomationRunResult::Skipped);
})->with([
    'type' => [['types' => ['order']], true],
    'other type' => [['types' => ['inquiry']], false],
    'channel' => [['channels' => ['web']], true],
    'other channel' => [['channels' => ['manual']], false],
    'sum from' => [['total_from' => '60000.00'], true],
    'sum from above' => [['total_from' => '60000.01'], false],
    'sum to' => [['total_to' => '60000.00'], true],
    'sum to below' => [['total_to' => '59999.99'], false],
    'delivery' => [['delivery_methods' => ['Самовывоз']], true],
    'other delivery' => [['delivery_methods' => ['Почта']], false],
    'payment' => [['payment_methods' => ['Наличными при получении']], true],
    'other payment' => [['payment_methods' => ['Картой']], false],
    'no company' => [['has_company' => false], true],
    'with a company' => [['has_company' => true], false],
    'other group' => [['group_ids' => [999999]], false],
]);

it('matches the group of the buyer (AR-03)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, $mail);
    $order = automationCheckout();
    $group = CustomerGroup::factory()->create();
    $order->forceFill(['customer_group_id' => $group->id])->save();
    $rule->update(['conditions' => ['group_ids' => [$group->id]]]);
    AutomationRun::query()->delete();

    app()->call([new RunAutomationRule($rule->id, 'order_created', 'order', $order->id, 'created'), 'handle']);

    expect(runOf($rule)->result)->toBe(AutomationRunResult::Done);
});

it('fires when the status became one of the chosen ones, with the history row as the key (AR-03, AR-05)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderStatusChanged, $mail, ['statuses' => ['confirmed']]);
    $admin = User::factory()->admin()->create();
    $order = automationCheckout();
    expect(runOf($rule))->toBeNull();

    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, $admin);
    app(AutomationDispatcher::class)->statusChanged($order->refresh(), OrderStatus::Confirmed);

    Mail::assertSent(AutomationNoticeMail::class, 1);
    $history = OrderStatusHistory::query()->where('order_id', $order->id)->where('to_status', 'confirmed')->value('id');
    expect(runOf($rule)->event_key)->toBe((string) $history);
});

it('fires once per request when the sum is reached, at creation or after an edit (AR-03)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderTotalReached, $mail, ['total_from' => '50000.00']);
    $unit = sellable(['base_price' => '20000.00', 'stock_qty' => 50]);
    $cart = cartWith($unit);
    $cart->items()->update(['qty' => 2]);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    expect($order->total)->toBe('40000.00')->and(runOf($rule))->toBeNull();

    saveEdit($order, withQty($order, $unit, 3), User::factory()->admin()->create());
    saveEdit($order, withQty($order, $unit, 4), User::factory()->admin()->create());

    Mail::assertSent(AutomationNoticeMail::class, 1);
    expect(AutomationRun::query()->count())->toBe(1)->and(runOf($rule)->event_key)->toBe('total');
});

it('does not use up «once per request» with a run that did nothing (AR-05)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderTotalReached, $mail, ['total_from' => '50000.00', 'types' => ['order']]);
    Queue::fake([RunAutomationRule::class]);
    $order = automationCheckout();
    $order->forceFill(['total' => '1000.00'])->save();
    app()->call([Queue::pushed(RunAutomationRule::class)->first(), 'handle']);
    expect(runOf($rule)->result)->toBe(AutomationRunResult::Skipped);

    $order->forceFill(['total' => '60000.00'])->save();
    app()->call([new RunAutomationRule($rule->id, 'order_total_reached', 'order', $order->id, 'total'), 'handle']);

    expect(runOf($rule)->result)->toBe(AutomationRunResult::Done)->and(AutomationRun::query()->count())->toBe(1);
});

it('collects the low stock notices into one message, once a day per unit (AR-05, AR-06)', function (): void {
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3, 'stock_tracking' => true]);
    $rule = automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'shop', 'text' => 'Заказать {sku}']]);
    $first = sellable(['stock_qty' => 5, 'sku' => 'LOW-1']);
    $second = sellable(['stock_qty' => 4, 'sku' => 'LOW-2']);
    $stock = app(StockService::class);

    $stock->setStock($first, 3);
    $stock->setStock($second, 0);
    // The same unit again the same day: the outer loop of an accounting program.
    $stock->setStock($first, 9);
    $stock->setStock($first, 1);
    Mail::assertNothingSent();
    expect(AutomationRun::query()->count())->toBe(2);

    $this->artisan('shop:integrations')->assertSuccessful();
    $this->artisan('shop:integrations')->assertSuccessful();

    Mail::assertSent(AutomationNoticeMail::class, 1);
    Mail::assertSent(AutomationNoticeMail::class, function (AutomationNoticeMail $sent): bool {
        $text = implode("\n", $sent->lines);

        return str_contains($text, 'LOW-1') && str_contains($text, 'LOW-2') && str_contains($text, 'Заказать LOW-2');
    });
    expect(runOf($rule, $first->id)->results[0]['code'])->toBe('queued')
        ->and(runOf($rule, $first->id)->event_key)->toBe(now()->format('Y-m-d'));
});

it('lists at most 50 units and says how many more (AR-06)', function (): void {
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3]);
    automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'shop']]);
    $stock = app(StockService::class);

    foreach (range(1, 53) as $i) {
        $stock->setStock(sellable(['stock_qty' => 9]), 1);
    }

    $this->artisan('shop:integrations')->assertSuccessful();

    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $sent): bool => count($sent->lines) === 52 && $sent->lines[51] === __('automation.notice.more', ['count' => 3]));
});

it('watches only units above the threshold, and «only zero» waits for zero (AR-03)', function (): void {
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3]);
    $zero = automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'shop']], ['only_zero' => true]);
    $category = automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'shop']], ['category_ids' => [999999]]);
    $unit = sellable(['stock_qty' => 9]);
    $stock = app(StockService::class);

    $stock->setStock($unit, 2);
    expect(runOf($zero))->toBeNull()->and(runOf($category)->result)->toBe(AutomationRunResult::Skipped);

    $stock->setStock($unit, 0);
    expect(runOf($zero)->result)->toBe(AutomationRunResult::Done);
});

it('raises no low stock event while the thresholds are off (AR-03, LS-01)', function (): void {
    warehouse(['low_stock_enabled' => false]);
    sales(['low_stock_threshold' => 3]);
    automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'shop']]);

    app(StockService::class)->setStock(sellable(['stock_qty' => 9]), 0);

    expect(AutomationRun::query()->count())->toBe(0);
});

it('fires on an approved wholesale application and tags the customer (AR-03)', function (): void {
    $tag = customerTag();
    $approved = automationRule(AutomationTrigger::WholesaleCustomer, [['type' => 'add_tag', 'tag_id' => $tag->id]], ['stage' => 'approved']);
    $submitted = automationRule(AutomationTrigger::WholesaleCustomer, [['type' => 'notify_email', 'to' => 'shop']], ['stage' => 'submitted']);
    $customer = Customer::factory()->create(['email_verified_at' => now()]);
    $service = app(WholesaleApplicationService::class);

    $application = $service->submit($customer, ['company_name' => 'ООО Ромашка', 'inn' => '7707083893', 'contact_name' => 'Иван', 'phone' => '+79001234567'], '127.0.0.1', 'Pest');
    expect(runOf($submitted)->result)->toBe(AutomationRunResult::Done)->and(runOf($approved))->toBeNull();

    $service->approve($application, CustomerGroup::factory()->create(), User::factory()->admin()->create());

    expect(runOf($approved)->result)->toBe(AutomationRunResult::Done)
        ->and(runOf($approved)->event_key)->toBe($application->id.':approved')
        ->and($customer->tags()->pluck('name')->all())->toBe(['Опт: новый']);
    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $sent): bool => ! str_contains(implode($sent->lines), 'Ромашка'));
});

it('fires for a manual order, which raises no OrderCreated event (AR-03)', function () use ($mail): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, $mail, ['types' => [OrderType::Order->value]]);
    manualOrders();
    $order = app(OrderEditor::class)->createManual(manualData([manualItem(sellable())]), User::factory()->admin()->create());

    expect(runOf($rule, $order->id)?->result)->toBe(AutomationRunResult::Done);
});

it('writes the line of the rule into the history of the request (AR-07)', function (): void {
    $tag = orderTag();
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'add_tag', 'tag_id' => $tag->id]], [], ['name' => 'Крупные']);
    $order = automationCheckout();

    $line = OrderChange::query()->where('order_id', $order->id)->where('field', 'automation')->sole();
    $rows = collect(app(OrderTimeline::class)->for($order->refresh()))->flatMap(fn (array $entry): array => $entry['rows']);

    expect($line->new_value)->toBe('поставлена метка «Крупный»')->and($line->user_id)->toBeNull()
        ->and($rows->all())->toContain(['title' => 'Правило «Крупные»', 'old' => null, 'new' => 'поставлена метка «Крупный»']);
});

it('queues nothing for any event raised while a rule is working (AR-06)', function () use ($mail): void {
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3]);
    Queue::fake([RunAutomationRule::class]);
    $order = automationCheckout();
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, User::factory()->create());
    $application = WholesaleApplication::factory()->create();
    $unit = sellable(['stock_qty' => 1]);

    automationRule(AutomationTrigger::OrderCreated, $mail);
    automationRule(AutomationTrigger::OrderTotalReached, $mail, ['total_from' => '1.00']);
    automationRule(AutomationTrigger::OrderStatusChanged, $mail, ['statuses' => ['confirmed']]);
    automationRule(AutomationTrigger::LowStock, $mail);
    automationRule(AutomationTrigger::WholesaleCustomer, $mail, ['stage' => 'approved']);

    $dispatcher = app(AutomationDispatcher::class);
    $events = [
        'created' => fn () => $dispatcher->orderCreated($order),
        'changed' => fn () => $dispatcher->orderChanged($order),
        'status' => fn () => $dispatcher->statusChanged($order, OrderStatus::Confirmed),
        'stock' => fn () => $dispatcher->stockChanged(new StockWatch([['unit' => $unit, 'stock' => 9, 'reserved' => 0]])),
        'wholesale' => fn () => $dispatcher->wholesale($application, 'approved'),
    ];

    foreach ($events as $event) {
        app(AutomationContext::class)->during($event);
    }

    Queue::assertNotPushed(RunAutomationRule::class);

    // The same calls outside a rule do queue, so each of them reaches its rule.
    $pushed = [];

    foreach ($events as $name => $event) {
        $before = Queue::pushed(RunAutomationRule::class)->count();
        $event();
        $pushed[$name] = Queue::pushed(RunAutomationRule::class)->count() - $before;
    }

    expect($pushed)->toBe(['created' => 2, 'changed' => 1, 'status' => 1, 'stock' => 1, 'wholesale' => 1]);
});
