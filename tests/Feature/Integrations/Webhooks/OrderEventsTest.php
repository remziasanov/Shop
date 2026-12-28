<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Events\OrderChangedForReports;
use App\Jobs\DeliverWebhook;
use App\Models\Order;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Integrations\Webhooks\OrderWebhooks;
use App\Services\Integrations\Webhooks\WebhookEndpointIndex;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** @return array<string, mixed> */
function webhookBody(WebhookDelivery $delivery): array
{
    return json_decode((string) $delivery->payload, true);
}

beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    $this->queue = app('queue');
    webhooksOn();
});

it('creates one message per subscribed address when an order is created (WH-03, WH-04, WH-07)', function (): void {
    $endpoint = webhookEndpoint();
    webhookEndpoint([WebhookEvent::StockChanged]);

    $order = app(OrderService::class)->createFromCart(cartWith(sellable(['name' => 'Чайник', 'base_price' => '600.00'])), checkoutData());

    $delivery = WebhookDelivery::query()->sole();
    expect($delivery->webhook_endpoint_id)->toBe($endpoint->id)
        ->and($delivery->event)->toBe(WebhookEvent::OrderCreated)
        ->and($delivery->subject_type)->toBe('order')
        ->and($delivery->subject_id)->toBe($order->id)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->payload_sha256)->toBe(hash('sha256', (string) $delivery->payload))
        ->and($delivery->payload_bytes)->toBe(strlen((string) $delivery->payload));
    Queue::assertPushed(DeliverWebhook::class, 1);

    $body = webhookBody($delivery);
    expect($body['id'])->toBe($delivery->event_uuid)
        ->and($body['event'])->toBe('order.created')
        ->and($body['api_version'])->toBe(1)
        ->and($body['shop'])->toBe(config('app.url'))
        ->and($body['data']['number'])->toBe($order->number)
        ->and($body['data']['totals']['total'])->toBe('600.00')
        ->and($body['data']['items'][0]['name'])->toBe('Чайник')
        ->and($body['data'])->not->toHaveKey('customer');

    // No value of the buyer anywhere in the body.
    foreach ([$order->customer_name, $order->customer_phone, $order->customer_email, 'Тестоград'] as $value) {
        expect((string) $delivery->payload)->not->toContain((string) $value);
    }
});

it('sends contacts only with the address switch and the policy flag (WH-04, NF-178)', function (): void {
    webhooksOn(['integrations_policy_ack' => true]);
    webhookEndpoint(attributes: ['with_contacts' => true]);
    webhookEndpoint();

    $order = app(OrderService::class)->createFromCart(cartWith(sellable()), checkoutData());

    $bodies = WebhookDelivery::query()->orderBy('webhook_endpoint_id')->get()->map(fn (WebhookDelivery $d): array => webhookBody($d));
    expect($bodies[0]['data']['customer']['email'])->toBe($order->customer_email)
        ->and($bodies[1]['data'])->not->toHaveKey('customer');
});

it('tells about status changes but not about quiet steps (WH-03, DO-10)', function (): void {
    $endpoint = webhookEndpoint([WebhookEvent::OrderStatusChanged]);
    $order = newOrder();
    $admin = User::factory()->admin()->create();

    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, $admin);
    expect(WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->count())->toBe(1)
        ->and(webhookBody(WebhookDelivery::query()->sole())['data']['status'])->toBe('confirmed');

    app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Ready, $admin, quiet: true);
    expect(WebhookDelivery::query()->count())->toBe(1);
});

it('keeps only the chosen request types (WH-03)', function (): void {
    webhookEndpoint(attributes: ['request_types' => [OrderType::Reservation->value]]);

    app(OrderService::class)->createFromCart(cartWith(sellable()), checkoutData());

    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('creates no message when the transaction rolls back (WH-03)', function (): void {
    webhookEndpoint();
    $order = newOrder();

    try {
        DB::transaction(function () use ($order): void {
            app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, User::factory()->admin()->create());

            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('replaces a waiting order.updated of the same order instead of adding one (WH-03)', function (): void {
    webhookEndpoint([WebhookEvent::OrderUpdated]);
    $order = newOrder(['customer_comment' => null]);

    OrderChangedForReports::dispatch($order);
    $first = WebhookDelivery::query()->sole();
    $order->forceFill(['total' => '1200.00', 'version' => 2])->save();
    OrderChangedForReports::dispatch($order);

    $replaced = WebhookDelivery::query()->sole();
    expect($replaced->id)->toBe($first->id)
        ->and($replaced->event_uuid)->toBe($first->event_uuid)
        ->and(webhookBody($replaced)['data']['totals']['total'])->toBe('1200.00')
        ->and(webhookBody($replaced)['data']['version'])->toBe(2);

    // One already tried keeps its body under its id and is cancelled.
    $replaced->forceFill(['attempts' => 1])->save();
    OrderChangedForReports::dispatch($order);
    expect(WebhookDelivery::query()->pluck('status')->map->value->all())->toBe(['cancelled', 'pending']);
});

it('sends a deleted order as a tombstone (WH-03)', function (): void {
    webhookEndpoint([WebhookEvent::OrderUpdated]);
    $order = newOrder();

    app(OrderService::class)->delete($order, User::factory()->admin()->create());

    $data = webhookBody(WebhookDelivery::query()->sole())['data'];
    expect($data['deleted'])->toBeTrue()->and($data['number'])->toBe($order->number)->and($data)->not->toHaveKey('items');
});

it('cuts a very long order down and says so (WH-04)', function (): void {
    webhookEndpoint();
    $order = Order::factory()->create();
    $rows = [];

    foreach (range(1, 502) as $i) {
        $rows[] = ['order_id' => $order->id, 'name' => 'Товар '.$i, 'sku' => 'S'.$i, 'unit' => 'шт', 'qty' => 1, 'returned_qty' => 0, 'price' => '1.00', 'total' => '1.00', 'auto_discount' => '0.00', 'created_at' => now(), 'updated_at' => now()];
    }

    DB::table('order_items')->insert($rows);
    OrderChangedForReports::dispatch($order);

    $body = webhookBody(WebhookDelivery::query()->sole());
    expect($body['data']['items'])->toHaveCount(500)->and($body['data']['items_truncated'])->toBeTrue();
});

it('costs exactly the queries stated by NF-176, counting all of them', function (int $addresses): void {
    // The real database queue, so that the insert of every job is counted.
    config(['queue.default' => 'database']);
    $realQueue = $this->queue;
    Queue::swap($realQueue);
    $admin = User::factory()->admin()->create();
    $queries = function (Closure $action): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $confirm = function () use ($admin, $queries): int {
        $order = newOrder();
        Cache::forget('webhooks.active');

        return count($queries(fn () => app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Confirmed, $admin)));
    };

    webhooksOn(['webhooks_enabled' => false]);
    Queue::swap($realQueue);
    $confirm(); // warms what is read once per process
    $off = $confirm();
    webhooksOn();
    Queue::swap($realQueue);

    foreach (range(1, $addresses) as $i) {
        webhookEndpoint([WebhookEvent::OrderStatusChanged, WebhookEvent::OrderUpdated]);
    }

    // The status change: the addresses (cold cache), the order, its lines; per address the message and its job.
    expect($confirm() - $off)->toBe(3 + 2 * $addresses);

    $order = newOrder();
    $publish = fn () => app(OrderWebhooks::class)->publish(WebhookEvent::OrderUpdated, $order);
    app(WebhookEndpointIndex::class)->all();

    // A new `order.updated`: order, lines; per address the waiting one, the queue limit, the message, the job.
    expect($queries($publish))->toHaveCount(2 + 4 * $addresses);
    // Replacing a waiting one: per address the lookup and the update.
    $this->travel(1)->seconds();
    expect($queries($publish))->toHaveCount(2 + 2 * $addresses);
    // Nothing changed within the same second: the lookup only.
    expect($queries($publish))->toHaveCount(2 + $addresses);
})->with([1, 2]);

it('keeps the id of a waiting order.updated when nothing in it changed (WH-03)', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    webhookEndpoint([WebhookEvent::OrderUpdated]);
    $order = newOrder();

    app(OrderWebhooks::class)->publish(WebhookEvent::OrderUpdated, $order);
    app(OrderWebhooks::class)->publish(WebhookEvent::OrderUpdated, $order);

    expect(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatus::Pending);
});

it('does nothing at all while webhooks are off (WH-01, NF-173)', function (): void {
    webhookEndpoint();
    webhooksOn(['webhooks_enabled' => false]);
    DB::enableQueryLog();

    $order = app(OrderService::class)->createFromCart(cartWith(sellable()), checkoutData());
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, User::factory()->admin()->create());

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'webhook_')))->toHaveCount(0)
        ->and(WebhookDelivery::query()->count())->toBe(0);
    Queue::assertNotPushed(DeliverWebhook::class);
});
