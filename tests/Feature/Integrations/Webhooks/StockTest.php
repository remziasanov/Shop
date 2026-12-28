<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\WebhookEvent;
use App\Events\OrderChangedForReports;
use App\Jobs\CollectStockWebhooks;
use App\Models\Product;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookStockMark;
use App\Services\Integrations\Webhooks\StockWebhooks;
use App\Services\Integrations\Webhooks\WebhookOutbox;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    sales(['min_order_amount' => 0]);
    webhooksOn();
});

/** @return list<array<string, mixed>> */
function stockItems(int $index = 0): array
{
    $delivery = WebhookDelivery::query()->orderBy('id')->get()[$index];

    return json_decode((string) $delivery->payload, true)['data']['items'];
}

it('marks a changed unit once and sends the current figures, not the history (WH-10)', function (): void {
    $endpoint = webhookEndpoint([WebhookEvent::StockChanged]);
    $product = sellable(['sku' => 'ST-1', 'stock_qty' => 10]);
    $stock = app(StockService::class);

    foreach (range(9, 3) as $qty) {
        $stock->setStock($product->refresh(), $qty);
    }

    expect(WebhookStockMark::query()->count())->toBe(1);
    Queue::assertPushed(CollectStockWebhooks::class, 1);

    collectStock();

    expect(WebhookStockMark::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(1)
        ->and(WebhookDelivery::query()->sole()->webhook_endpoint_id)->toBe($endpoint->id)
        ->and(stockItems())->toBe([['sku' => 'ST-1', 'stock' => 3, 'reserved' => 0, 'available' => 3, 'tracked' => true]]);
});

it('marks what an order changes and nothing for a card with variants (WH-10)', function (): void {
    webhookEndpoint([WebhookEvent::StockChanged]);
    $type = optionWith('Размер', ['S', 'M']);
    $card = variantCard(['sku' => 'CARD'], $type);
    $variant = variantOf($card, [$type->values[0]], ['sku' => 'VAR-S', 'stock_qty' => 5]);

    app(StockService::class)->setStock($variant, 4);
    app(OrderService::class)->createFromCart(cartWith(sellable(['sku' => 'ST-2'])), checkoutData());
    collectStock();

    expect(collect(stockItems())->pluck('sku')->sort()->values()->all())->toBe(['ST-2', 'VAR-S']);
});

it('sends 200 units a message (WH-10)', function (): void {
    webhookEndpoint([WebhookEvent::StockChanged]);
    $ids = Product::factory()->count(250)->create(['stock_qty' => 1])->modelKeys();
    WebhookStockMark::query()->insert(array_map(fn (int $id): array => ['product_id' => $id, 'variant_key' => 0, 'marked_at' => now()], $ids));

    collectStock();

    expect(WebhookDelivery::query()->count())->toBe(2)
        ->and(stockItems(0))->toHaveCount(200)
        ->and(stockItems(1))->toHaveCount(50);
});

it('does nothing for stock while off or with no address for it (WH-01, WH-10, NF-176)', function (array $events, bool $enabled): void {
    webhooksOn(['webhooks_enabled' => $enabled]);
    webhookEndpoint($events);
    $product = sellable();
    app(StockService::class)->setStock($product, 1);
    Cache::flush();
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(StockService::class)->setStock($product->refresh(), 2);

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'webhook_stock_marks')))->toHaveCount(0)
        ->and(WebhookStockMark::query()->count())->toBe(0);
    Queue::assertNotPushed(CollectStockWebhooks::class);
})->with([
    'off' => [[WebhookEvent::StockChanged], false],
    'no subscriber' => [[WebhookEvent::OrderCreated], true],
]);

it('costs one upsert of marks per operation (NF-176)', function (): void {
    webhookEndpoint([WebhookEvent::StockChanged]);
    $product = sellable();
    app(StockService::class)->setStock($product, 9);
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(StockService::class)->setStock($product->refresh(), 8);

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'webhook_')))->toHaveCount(1);
});

it('marks nothing when the operation rolls back (WH-03)', function (): void {
    webhookEndpoint([WebhookEvent::StockChanged]);
    $product = sellable();

    try {
        DB::transaction(function () use ($product): void {
            app(StockService::class)->setStock($product, 1);

            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookStockMark::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('skips stock and update messages of a full queue but never new orders (WH-09)', function (): void {
    $endpoint = webhookEndpoint();
    $rows = array_map(fn (int $i): array => [
        'webhook_endpoint_id' => $endpoint->id, 'event' => 'ping', 'event_uuid' => sprintf('%036d', $i), 'payload_sha256' => 'x', 'payload_bytes' => 1,
        'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
    ], range(1, WebhookOutbox::MAX_PENDING));

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('webhook_deliveries')->insert($chunk);
    }

    app(StockService::class)->setStock(sellable(), 1);
    collectStock();
    $order = newOrder();
    OrderChangedForReports::dispatch($order);
    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, User::factory()->admin()->create());

    expect(WebhookDelivery::query()->where('event', 'stock.changed')->count())->toBe(0)
        ->and(WebhookDelivery::query()->where('event', 'order.updated')->count())->toBe(0)
        ->and(WebhookDelivery::query()->where('event', 'order.status_changed')->count())->toBe(1)
        ->and(Cache::has(WebhookOutbox::overflowKey($endpoint->id)))->toBeTrue();
});

it('writes the marks in one upsert in a fixed order and retries a deadlock once (WH-10, NF-176)', function (): void {
    webhookEndpoint([WebhookEvent::StockChanged]);
    $units = [sellable(['sku' => 'ORD-1']), sellable(['sku' => 'ORD-2'])];
    $statements = [];

    DB::beforeExecuting(function (string $query, array $bindings) use (&$statements): void {
        if (! str_contains($query, 'webhook_stock_marks')) {
            return;
        }

        $statements[] = $bindings;

        if (count($statements) === 1) {
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    app(StockWebhooks::class)->touch(array_reverse($units));

    expect($statements)->toHaveCount(2)
        ->and($statements[1])->toBe($statements[0])
        ->and(WebhookStockMark::query()->orderBy('id')->pluck('product_id')->all())->toBe([$units[0]->id, $units[1]->id]);
    Queue::assertPushed(CollectStockWebhooks::class, 1);
});
