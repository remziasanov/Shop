<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    apiOn();
    $this->travelTo('2027-02-01 12:00:00');
    [, $this->token] = apiToken([ApiAbility::OrdersRead]);
});

function apiOrder(string $updatedAt, array $attributes = []): Order
{
    $order = Order::factory()->create($attributes);
    OrderItem::factory()->forProduct(Product::factory()->create(), 2)->create(['order_id' => $order->id]);
    DB::table('orders')->where('id', $order->id)->update(['updated_at' => $updatedAt, 'created_at' => $updatedAt]);

    return $order->fresh();
}

it('pages by (updated_at, id) without OFFSET and without gaps or repeats (API-06)', function (): void {
    // Two share a moment: the id breaks the tie.
    $orders = [apiOrder('2027-02-01 09:00:00'), apiOrder('2027-02-01 10:00:00'), apiOrder('2027-02-01 10:00:00'), apiOrder('2027-02-01 10:00:00'), apiOrder('2027-02-01 11:00:00')];
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $numbers = [];
    $cursor = null;

    do {
        $response = apiCall($this, 'GET', 'orders?limit=2'.($cursor === null ? '' : '&cursor='.$cursor), $this->token)->assertOk();
        array_push($numbers, ...array_column($response->json('items'), 'number'));
        $cursor = $response->json('next_cursor');
    } while ($cursor !== null);

    expect($numbers)->toBe(array_map(fn (Order $order): string => $order->number, $orders))
        ->and(implode(' ', $sql))->not->toContain('offset');
});

it('filters by time, status and type, with reservations and inquiries only on demand (API-06)', function (): void {
    $old = apiOrder('2027-01-10 10:00:00');
    $new = apiOrder('2027-01-30 10:00:00');
    $cancelled = apiOrder('2027-01-31 10:00:00', ['status' => OrderStatus::Cancelled]);
    $reservation = Order::factory()->reservation()->create();
    DB::table('orders')->where('id', $reservation->id)->update(['updated_at' => '2027-01-31 11:00:00']);

    $numbers = fn (string $query): array => array_column(apiCall($this, 'GET', 'orders?'.$query, $this->token)->assertOk()->json('items'), 'number');

    expect($numbers(''))->toBe([$old->number, $new->number, $cancelled->number])
        ->and($numbers('updated_since=2027-01-20T00:00:00%2B03:00'))->toBe([$new->number, $cancelled->number])
        ->and($numbers('updated_since=2027-01-30T07:00:00Z'))->toBe([$new->number, $cancelled->number])
        ->and($numbers('created_since=2027-01-31'))->toBe([$cancelled->number])
        ->and($numbers('status=cancelled'))->toBe([$cancelled->number])
        ->and($numbers('type=reservation'))->toBe([$reservation->number]);

    foreach (['updated_since=yesterday', 'status=x', 'type=x', 'limit=0', 'limit=101', 'cursor=!!'] as $bad) {
        apiCall($this, 'GET', 'orders?'.$bad, $this->token)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields']]);
    }
});

it('leaves out the last 60 seconds (API-06)', function (): void {
    $old = apiOrder('2027-02-01 11:59:00');
    apiOrder('2027-02-01 11:59:01');

    expect(array_column(apiCall($this, 'GET', 'orders', $this->token)->json('items'), 'number'))->toBe([$old->number]);
});

it('returns a deleted request as a tombstone, and one order or 404 (API-06)', function (): void {
    $order = apiOrder('2027-02-01 09:00:00');
    $order->delete();
    DB::table('orders')->where('id', $order->id)->update(['updated_at' => '2027-02-01 09:00:00']);

    $item = apiCall($this, 'GET', 'orders', $this->token)->json('items.0');
    expect(array_keys($item))->toBe(['number', 'uuid', 'deleted', 'deleted_at'])->and($item['deleted'])->toBeTrue();
    apiCall($this, 'GET', 'orders/'.$order->number, $this->token)->assertOk()->assertJsonPath('deleted', true);
    apiCall($this, 'GET', 'orders/NOPE', $this->token)->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('sends contacts only with the ability and the policy flag (API-06, NF-178)', function (): void {
    $contacts = [
        'customer_name' => 'Zoya Unique-Name', 'customer_phone' => '+79990001122', 'customer_email' => 'zoya.unique@example.test',
        'delivery_address' => 'Unique Street 17', 'customer_comment' => 'ring-twice-unique',
        'payer_snapshot' => ['company' => ['name' => 'UniqueCorp LLC', 'inn' => '7701234567', 'legal_address' => 'Unique Legal 3']],
    ];
    $order = apiOrder('2027-02-01 09:00:00', $contacts);
    $values = ['Zoya Unique-Name', '+79990001122', 'zoya.unique@example.test', 'Unique Street 17', 'ring-twice-unique', 'UniqueCorp', '7701234567', 'Unique Legal 3'];
    [, $withContacts] = apiToken([ApiAbility::OrdersRead, ApiAbility::OrdersContacts]);

    apiOn(['integrations_policy_ack' => true]);

    foreach (['orders', 'orders/'.$order->number] as $path) {
        $plain = apiCall($this, 'GET', $path, $this->token)->assertOk()->getContent();
        $full = apiCall($this, 'GET', $path, $withContacts)->assertOk()->getContent();

        foreach ($values as $value) {
            expect($plain)->not->toContain($value)->and($full)->toContain($value);
        }
    }

    apiCall($this, 'GET', 'orders', $this->token)->assertJsonPath('items.0.has_company', true);
    apiOn(['integrations_policy_ack' => false]);
    expect(apiCall($this, 'GET', 'orders', $withContacts)->getContent())->not->toContain('Zoya');
});

it('reads a page with at most 4 queries whatever the number of orders (NF-176, API-06)', function (): void {
    foreach (range(1, 8) as $i) {
        apiOrder('2027-02-01 0'.$i.':00:00');
    }

    apiCall($this, 'GET', 'orders', $this->token)->assertOk();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    apiCall($this, 'GET', 'orders', $this->token)->assertOk()->assertJsonCount(8, 'items');

    // The token check is one of them.
    expect(count($queries))->toBeLessThanOrEqual(5)
        ->and(count(array_filter($queries, fn (string $sql): bool => ! str_contains($sql, 'api_tokens'))))->toBeLessThanOrEqual(4);
});

it('keeps 4 queries a page with tags and contacts, for 1 request and for 50 (NF-176, API-06, AR-02)', function (): void {
    apiOn(['integrations_policy_ack' => true, 'tags_enabled' => true]);
    [, $token] = apiToken([ApiAbility::OrdersRead, ApiAbility::OrdersContacts]);
    $customer = Customer::factory()->create();
    $customer->tags()->attach([customerTag('Постоянный')->id]);
    $late = orderTag('Позже');
    $late->forceFill(['position' => 2])->save();
    $early = orderTag('Сначала');
    $early->forceFill(['position' => 1])->save();
    $count = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        apiCall($this, 'GET', 'orders', $token)->assertOk();
        $queries = array_filter(DB::getQueryLog(), fn (array $row): bool => ! str_contains($row['query'], 'api_tokens'));
        DB::disableQueryLog();

        return count($queries);
    };
    $add = function (int $hour) use ($customer, $late, $early): void {
        $order = apiOrder(sprintf('2027-02-01 %02d:%02d:00', intdiv($hour, 60), $hour % 60), ['customer_id' => $customer->id]);
        $order->tags()->attach([$late->id, $early->id]);
        DB::table('orders')->where('id', $order->id)->update(['updated_at' => $order->created_at]);
    };

    $add(1);
    apiCall($this, 'GET', 'orders', $token)->assertOk();
    $one = $count();

    foreach (range(2, 50) as $i) {
        $add($i);
    }

    expect($one)->toBe(4)->and($count())->toBe(4);

    apiOrder('2027-02-01 11:00:00');
    $items = apiCall($this, 'GET', 'orders?limit=100', $token)->json('items');
    expect($items)->toHaveCount(51)
        ->and($items[0]['tags'])->toBe(['Сначала', 'Позже'])
        ->and($items[0]['customer']['tags'])->toBe(['Постоянный'])
        ->and($items[50]['tags'])->toBe([])
        ->and($items[50]['customer']['tags'])->toBe([]);
});
