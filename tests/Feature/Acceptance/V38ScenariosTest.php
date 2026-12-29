<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\ApiIdempotencyState;
use App\Enums\AuditAction;
use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Enums\ExchangeRunState;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PriceChangeSource;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Enums\WebhookEvent;
use App\Enums\WebhookFailure;
use App\Exceptions\ImportBusyException;
use App\Filament\Resources\Automation\AutomationRules\Pages\CreateAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\ListAutomationRules;
use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\ListExchangeSources;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Jobs\AssignOrderManagers;
use App\Jobs\CollectStockWebhooks;
use App\Jobs\DeliverWebhook;
use App\Jobs\RunAutomationRule;
use App\Jobs\SendOrderNotifications;
use App\Jobs\SendWebhookAlert;
use App\Mail\ExchangeAlertMail;
use App\Models\AdminAuditEntry;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\ExchangeRun;
use App\Models\Export;
use App\Models\GiftCertificate;
use App\Models\Import;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\OrderStatusHistory;
use App\Models\PriceHistory;
use App\Models\PriceRule;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\StockMovement;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookStockMark;
use App\Services\Automation\AutomationDispatcher;
use App\Services\Automation\AutomationRuleIndex;
use App\Services\Automation\AutomationRules;
use App\Services\Automation\RuleRunner;
use App\Services\Customers\WholesaleApplicationService;
use App\Services\Export\ExportManager;
use App\Services\Import\HostResolver;
use App\Services\Import\ImportRunner;
use App\Services\Integrations\Api\ApiOrderReader;
use App\Services\Integrations\Api\ApiTokens;
use App\Services\Integrations\Exchange\ExchangeImports;
use App\Services\Integrations\Exchange\ExchangePaths;
use App\Services\Integrations\Exchange\ExchangeSources;
use App\Services\Integrations\IntegrationSettingsWriter;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Stock\StockService;
use App\Services\Tags\Tags;
use App\Settings\IntegrationSettings;
use App\Settings\NotificationSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

require_once __DIR__.'/../../Support/order_edit.php';
require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/telegram_staff.php';

/**
 * Acceptance scenario 55 (TZ 14): webhooks, off → address → signature → failures and retries → switching off.
 */
it('runs scenario 55: webhooks from switched off to a broken receiver', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    Queue::fake();
    Http::preventStrayRequests();
    sales(['min_order_amount' => 0]);
    app()->instance(HostResolver::class, new FakeHostResolver(['inside.example.test' => ['10.1.2.3']]));
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    // Off: nothing is written, nothing is queued, no menu group.
    $cup = sellable(['sku' => 'CUP', 'name' => 'Чашка', 'base_price' => '600.00', 'stock_qty' => 100]);
    app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());
    expect(DB::table('webhook_deliveries')->count())->toBe(0)->and(DB::table('webhook_stock_marks')->count())->toBe(0);
    Queue::assertNotPushed(DeliverWebhook::class);
    $this->get('/admin')->assertDontSee('/admin/webhooks')->assertDontSee('/admin/webhook-journal');

    // Switched on; bad addresses are not saved, a good one is, with a secret shown once.
    app(IntegrationSettingsWriter::class)->save($admin, ['webhooks_enabled' => true]);
    $endpoints = app(WebhookEndpoints::class);
    $data = ['name' => 'Учётная программа', 'events' => ['order.created', 'order.status_changed', 'order.updated', 'stock.changed'], 'request_types' => ['order']];

    foreach ([
        'http://hooks.example.test/shop', 'https://user:pass@hooks.example.test/shop', 'https://127.0.0.1/x', 'https://0x7f.1/x',
        'https://inside.example.test/x', config('app.url').'/x',
    ] as $bad) {
        expect(fn () => $endpoints->create($admin, $data + ['url' => $bad]))->toThrow(ValidationException::class);
    }

    [$endpoint, $secret] = $endpoints->create($admin, $data + ['url' => 'https://hooks.example.test/shop']);
    expect($secret)->toStartWith('whsec_')
        ->and((string) json_encode(DB::table('webhook_endpoints')->get()))->not->toContain($secret)
        ->and((string) json_encode(AdminAuditEntry::query()->get()))->not->toContain($secret);

    // «Проверить» sends a ping at once; a manager without the right sees nothing.
    $status = 200;
    $slow = 0;
    Http::fake(['*' => function () use (&$status, &$slow) {
        $this->travel($slow)->seconds();

        return Http::response('', $status, $status === 302 ? ['Location' => 'https://127.0.0.1/'] : []);
    }]);
    $result = $endpoints->test($admin, $endpoint);
    expect($result->successful())->toBeTrue()->and($result->status)->toBe(200);
    $this->actingAs(User::factory()->manager()->create())->get('/admin/webhooks')->assertForbidden();
    $this->actingAs($admin);

    // An order is placed: the receiver gets order.created, signed, without the buyer.
    $order = app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());
    $created = WebhookDelivery::query()->where('event', WebhookEvent::OrderCreated->value)->sole();
    runDelivery($created);
    Http::assertSent(fn (Request $request): bool => $request->header('X-Shop-Event')[0] === 'order.created'
        && $request->header('X-Shop-Signature')[0] === 'v1='.hash_hmac('sha256', $request->header('X-Shop-Timestamp')[0].'.'.$request->body(), $secret));
    $body = Http::recorded()->last()[0]->body();

    foreach (['Иван Тестов', 'ivan@example.com', '9001234567', '123-45-67'] as $value) {
        expect($body)->not->toContain($value);
    }

    try {
        DB::transaction(function () use ($cup): void {
            app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookDelivery::query()->where('event', WebhookEvent::OrderCreated->value)->count())->toBe(1);

    // A status change carries the old and the new status and the new version; two edits before sending make one message.
    app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Confirmed, $admin);
    $changed = json_decode((string) WebhookDelivery::query()->where('event', WebhookEvent::OrderStatusChanged->value)->sole()->payload, true)['data'];
    expect($changed['previous_status'])->toBe('new')->and($changed['status'])->toBe('confirmed')->and($changed['version'])->toBe($order->refresh()->version);

    foreach ([2, 3] as $qty) {
        app(OrderEditor::class)->apply($order->id, (int) $order->refresh()->version, withQty($order, $cup->refresh(), $qty), $admin);
    }

    expect(WebhookDelivery::query()->where('event', WebhookEvent::OrderUpdated->value)->count())->toBe(1);

    // An import changes 450 units: three messages with the current figures.
    WebhookStockMark::query()->delete();
    WebhookDelivery::query()->delete();
    $products = Product::factory()->count(450)->create(['stock_qty' => 1]);

    foreach ($products as $product) {
        app(StockService::class)->setStock($product, 5);
    }

    collectStock();
    $sizes = WebhookDelivery::query()->where('event', WebhookEvent::StockChanged->value)->orderBy('id')->get()
        ->map(fn (WebhookDelivery $d): int => count(json_decode((string) $d->payload, true)['data']['items']));
    expect($sizes->all())->toBe([200, 200, 50]);
    WebhookDelivery::query()->delete();

    // 500: seven attempts over about 33 hours with one delivery id, then dead. A redirect is not followed.
    $status = 500;
    $message = pendingDelivery($endpoint);

    foreach (range(1, 7) as $attempt) {
        $message = runDelivery($message);

        if ($message->status === WebhookDeliveryStatus::Pending) {
            $this->travelTo($message->next_attempt_at);
        }
    }

    expect($message->attempts)->toBe(7)->and($message->status)->toBe(WebhookDeliveryStatus::Dead)
        ->and($endpoint->refresh()->disabled_at)->toBeNull();
    $status = 200;
    $endpoints->test($admin, $endpoint->refresh());
    $status = 302;
    $sent = count(Http::recorded());
    expect(runDelivery(pendingDelivery($endpoint))->last_error)->toBe(WebhookFailure::Redirect)
        ->and(count(Http::recorded()))->toBe($sent + 1);

    // Two minutes of outage in a busy hour: a pause, the rest wait without attempts, the probe brings all 30 through.
    WebhookDelivery::query()->delete();
    $status = 200;
    $endpoints->test($admin, $endpoint->refresh());
    WebhookDelivery::query()->delete();
    $status = 500;
    $messages = collect(range(1, 30))->map(fn () => pendingDelivery($endpoint));
    $messages->each(fn (WebhookDelivery $m) => runDelivery($m));
    expect($endpoint->refresh()->paused_until?->isFuture())->toBeTrue()
        ->and(WebhookDelivery::query()->sum('attempts'))->toEqual(3);

    $status = 200;
    $this->travel(61)->seconds();

    foreach (range(1, 3) as $pass) {
        WebhookDelivery::query()->where('status', 'pending')->orderBy('id')->get()->each(fn (WebhookDelivery $m) => runDelivery($m));
        $this->travel(61)->seconds();
    }

    expect(WebhookDelivery::query()->where('status', 'sent')->count())->toBe(30)
        ->and($endpoint->refresh()->disabled_at)->toBeNull()->and($endpoint->pause_step)->toBe(0);

    // Slow answers: ten in a row pause the address; a minute of webhooks takes at most 20 seconds of the queue, so mail
    // is not held up.
    Cache::flush();
    $slow = 6;
    $this->travelTo(now()->addHour()->startOfMinute());
    $endpoint->forceFill(['slow_in_row' => 9])->save();
    $minute = now()->format('YmdHi');
    collect(range(1, 5))->map(fn () => pendingDelivery($endpoint))->each(fn (WebhookDelivery $m) => runDelivery($m));
    expect((int) Cache::get('webhooks:budget:'.$minute))->toBeLessThanOrEqual(20000)
        ->and($endpoint->refresh()->pause_step)->toBe(1);
    $slow = 0;
    Queue::fake();
    $this->travel(2)->minutes();
    app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());
    Queue::assertPushed(SendOrderNotifications::class);

    // 36 hours without success and at least ten failures: the address is switched off with one notice.
    $notifications = app(NotificationSettings::class);
    $notifications->notify_shop_email = true;
    $notifications->notify_emails = ['owner@example.test'];
    $notifications->save();
    $endpoint->forceFill(['paused_until' => null, 'pause_step' => 0, 'failures_since_success' => 9, 'failing_since' => now()->subHours(36), 'slow_in_row' => 0])->save();
    WebhookDelivery::query()->delete();
    $waiting = pendingDelivery($endpoint, ['next_attempt_at' => now()->addDay()]);
    $status = 500;
    runDelivery(pendingDelivery($endpoint));
    expect($endpoint->refresh()->disabled_reason)->toBe(WebhookDisableReason::Failures)
        ->and($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Cancelled);
    Queue::assertPushed(SendWebhookAlert::class, 1);
    Queue::assertPushed(SendWebhookAlert::class, fn (SendWebhookAlert $job): bool => $job->params['host'] === 'hooks.example.test');
    $count = WebhookDelivery::query()->count();
    app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());
    expect(WebhookDelivery::query()->count())->toBe($count)
        ->and($endpoints->enable($admin, $endpoint)->successful())->toBeFalse()
        ->and($endpoint->refresh()->disabled_at)->not->toBeNull();
    $status = 200;
    expect($endpoints->enable($admin, $endpoint)->successful())->toBeTrue();

    // Contacts only after the policy flag; a delivered body with them is erased.
    expect(fn () => $endpoints->setContacts($admin, $endpoint->refresh(), true))->toThrow(ValidationException::class);
    app(IntegrationSettingsWriter::class)->save($admin, ['integrations_policy_ack' => true]);
    $endpoints->setContacts($admin, $endpoint->refresh(), true);
    app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());
    $withContacts = WebhookDelivery::query()->where('event', WebhookEvent::OrderCreated->value)->latest('id')->firstOrFail();
    expect($withContacts->payload)->toContain('ivan@example.com');
    expect(runDelivery($withContacts)->payload)->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::WebhookContactsEnabled->value)->exists())->toBeTrue();

    // A rotation signs twice for a day; an unreadable secret switches the address off and sends nothing.
    $new = $endpoints->rotateSecret($admin, $endpoint->refresh());
    runDelivery(pendingDelivery($endpoint));
    expect(explode(',', Http::recorded()->last()[0]->header('X-Shop-Signature')[0]))->toHaveCount(2)->and($new)->not->toBe($secret);
    $this->travel(25)->hours();
    runDelivery(pendingDelivery($endpoint));
    expect(explode(',', Http::recorded()->last()[0]->header('X-Shop-Signature')[0]))->toHaveCount(1);
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['secret' => 'garbage']);
    $sent = count(Http::recorded());
    runDelivery(pendingDelivery($endpoint));
    expect($endpoint->refresh()->disabled_reason)->toBe(WebhookDisableReason::SecretUnreadable)
        ->and(count(Http::recorded()))->toBe($sent);

    // Off: no events, the address and the journal stay; after 31 days the journal is cleaned.
    app(IntegrationSettingsWriter::class)->save($admin, ['webhooks_enabled' => false]);
    $rows = WebhookDelivery::query()->count();
    app(OrderService::class)->createFromCart(cartWith($cup), checkoutData());
    expect(WebhookDelivery::query()->count())->toBe($rows)->and(WebhookEndpoint::query()->count())->toBe(1)->and($rows)->toBeGreaterThan(0);
    $this->travel(31)->days();
    Artisan::call('shop:cleanup');
    expect(WebhookDelivery::query()->count())->toBe(0)->and(Order::query()->count())->toBeGreaterThan(0);
});

/**
 * Acceptance scenario 56 (TZ 14): API, token → rights → stock and price writes → revocation.
 */
it('runs scenario 56: the API from switched off to a revoked token', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    config(['app.debug' => false]);
    sales(['stock_tracking' => true]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $queries = function (Closure $work): array {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $work();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $sql;
    };

    // Off: the ping answers like an address that did not exist before, whatever the header, with no query.
    app(IntegrationSettings::class)->api_enabled;
    $unknown = str_replace('no-such-route', '{p}', (string) apiCall($this, 'GET', 'no-such-route')->assertNotFound()->getContent());

    foreach ([null, 'shp_'.str_repeat('z', 40)] as $header) {
        $off = null;
        expect($queries(function () use ($header, &$off): void {
            $off = apiCall($this, 'GET', 'ping', $header);
        }))->toBe([])
            ->and($off->getStatusCode())->toBe(404)
            ->and(str_replace('ping', '{p}', (string) $off->getContent()))->toBe($unknown);
    }

    // Switched on, a token «1С: заказы» with orders.read for 365 days: the value once, the hash in the database.
    app(IntegrationSettingsWriter::class)->save($admin, ['api_enabled' => true]);
    $tokens = app(ApiTokens::class);
    [$ordersToken, $ordersValue] = $tokens->create($admin, ['name' => '1С: заказы', 'abilities' => ['orders.read'], 'days' => 365]);
    expect($ordersToken->expires_at->toDateString())->toBe('2028-02-29')
        ->and($ordersToken->token_hash)->toBe(hash('sha256', $ordersValue))
        ->and((string) json_encode(DB::table('api_tokens')->get()))->not->toContain($ordersValue);
    $clerk = staffWith(['api_tokens.manage', 'orders.view']);
    expect(fn () => $tokens->create($clerk, ['name' => 'x', 'abilities' => ['orders.read', 'orders.contacts']]))->toThrow(AuthorizationException::class);

    // No header, unknown, revoked and expired: one and the same 401; a token in the address: 400; the 11th failure: 429.
    [$revoked, $revokedValue] = $tokens->create($admin, ['name' => 'old', 'abilities' => ['orders.read']]);
    $tokens->revoke($admin, $revoked);
    [, $expiredValue] = apiToken([ApiAbility::OrdersRead], ['expires_at' => now()->subDay()]);
    $bodies = [];

    foreach ([null, 'shp_'.str_repeat('q', 40), $revokedValue, $expiredValue] as $value) {
        $bodies[] = apiCall($this, 'GET', 'orders', $value, null, [], '192.0.2.1')->assertStatus(401)->getContent();
    }

    expect(array_unique($bodies))->toHaveCount(1);
    apiCall($this, 'GET', 'orders?token='.$ordersValue, null, null, [], '192.0.2.2')->assertStatus(400);

    foreach (range(1, 10) as $attempt) {
        apiCall($this, 'GET', 'orders', 'shp_'.str_repeat('w', 40), null, [], '192.0.2.3')->assertStatus(401);
    }

    apiCall($this, 'GET', 'orders', 'shp_'.str_repeat('w', 40), null, [], '192.0.2.3')->assertStatus(429);

    // Orders: no contacts, 50 a page, a cursor without gaps; the last minute comes later; a tombstone; the manager job.
    $place = function (string $updatedAt): Order {
        $order = Order::factory()->create(['customer_name' => 'Ирина Уникальная', 'customer_phone' => '+79990002233', 'customer_email' => 'unique56@example.test']);
        OrderItem::factory()->forProduct(Product::factory()->create(), 1)->create(['order_id' => $order->id]);
        DB::table('orders')->where('id', $order->id)->update(['updated_at' => $updatedAt, 'created_at' => $updatedAt]);

        return $order->refresh();
    };
    $numbers = collect(range(1, 53))->map(fn (int $i): string => $place('2027-03-01 10:'.str_pad((string) intdiv($i, 2), 2, '0', STR_PAD_LEFT).':00')->number);
    $recent = $place('2027-03-01 11:59:30');
    $deleted = $place('2027-03-01 11:00:00');
    $deleted->delete();
    DB::table('orders')->where('id', $deleted->id)->update(['updated_at' => '2027-03-01 11:00:00']);
    $unassigned = $place('2027-01-01 10:00:00');
    OrderStatusHistory::query()->create(['order_id' => $unassigned->id, 'to_status' => OrderStatus::New, 'user_id' => $admin->id, 'source' => 'admin', 'created_at' => '2027-01-01 10:00:00']);

    $since = 'orders?updated_since=2027-03-01T00:00:00Z';
    $first = null;
    $sql = $queries(function () use ($since, $ordersValue, &$first): void {
        $first = apiCall($this, 'GET', $since, $ordersValue);
    });
    $first->assertOk()->assertJsonCount(50, 'items');
    $second = apiCall($this, 'GET', $since.'&cursor='.$first->json('next_cursor'), $ordersValue)->assertOk();
    $seen = [...array_column($first->json('items'), 'number'), ...array_column($second->json('items'), 'number')];
    expect(count(array_filter($sql, fn (string $q): bool => ! str_contains($q, 'api_tokens'))))->toBeLessThanOrEqual(4)
        ->and($second->json('next_cursor'))->toBeNull()
        ->and(array_values(array_diff($numbers->all(), $seen)))->toBe([])
        ->and($seen)->toContain($deleted->number)->not->toContain($recent->number)->not->toContain($unassigned->number)
        ->and(collect($second->json('items'))->firstWhere('number', $deleted->number))->toMatchArray(['deleted' => true])
        ->and($first->getContent().$second->getContent())->not->toContain('Уникальная')->not->toContain('+79990002233')->not->toContain('unique56@example.test');

    (new AssignOrderManagers)->handle(app(ReportDirtyDays::class));
    $this->travel(2)->minutes();
    $later = [];
    $cursor = null;

    do {
        $page = apiCall($this, 'GET', $since.($cursor === null ? '' : '&cursor='.$cursor), $ordersValue)->assertOk();
        array_push($later, ...array_column($page->json('items'), 'number'));
        $cursor = $page->json('next_cursor');
    } while ($cursor !== null);

    expect($unassigned->refresh()->manager_id)->toBe($admin->id)->and($later)->toContain($recent->number)->toContain($unassigned->number);
    apiCall($this, 'PUT', 'stock', $ordersValue, ['items' => [['sku' => 'X', 'stock' => 1]]])->assertForbidden();

    // «Склад»: 40 SKUs through StockService, 40 journal lines; other rows get their own codes.
    [$stockToken, $stockValue] = $tokens->create($admin, ['name' => 'Склад', 'abilities' => ['stock.read', 'stock.write']]);
    $items = collect(range(1, 40))->map(function (int $i): array {
        Product::factory()->create(['sku' => 'SKU-'.$i, 'stock_qty' => 100]);

        return ['sku' => 'SKU-'.$i, 'stock' => $i];
    })->all();
    Product::factory()->bundle()->create(['sku' => 'SKU-SET']);
    Product::factory()->create(['sku' => 'SKU-FREE', 'stock_qty' => null]);
    StockMovement::query()->delete();
    $rows = [...$items, ['sku' => 'SKU-NONE', 'stock' => 1], ['sku' => 'SKU-SET', 'stock' => 1], ['sku' => 'SKU-FREE', 'stock' => 1]];
    $put = fn (array $rows, array $headers = []) => apiCall($this, 'PUT', 'stock', $stockValue, ['items' => $rows], $headers);
    $first = $put($rows, ['Idempotency-Key' => 'receipt-1'])->assertOk();
    expect(array_count_values(array_column($first->json('items'), 'result')))->toBe(['ok' => 40, 'not_found' => 1, 'is_bundle' => 1, 'not_tracked' => 1])
        ->and(StockMovement::query()->where('comment', 'API: Склад')->count())->toBe(40)
        ->and(Product::query()->where('sku', 'SKU-7')->value('stock_qty'))->toBe(7);

    // The same key: the stored answer and no new lines, also after a cache flush; another body 409; a write at once 429;
    // a broken off request 409 in_progress; delta is refused.
    app(StockService::class)->setStock(Product::query()->where('sku', 'SKU-7')->firstOrFail(), 50);
    $lines = StockMovement::query()->count();
    Cache::flush();
    expect($put($rows, ['Idempotency-Key' => 'receipt-1'])->assertOk()->getContent())->toBe($first->getContent())
        ->and(StockMovement::query()->count())->toBe($lines);
    $put([['sku' => 'SKU-7', 'stock' => 1]], ['Idempotency-Key' => 'receipt-1'])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
    $lock = Cache::lock('api-write:'.$stockToken->id, 60);
    $lock->get();
    $put([['sku' => 'SKU-7', 'stock' => 1]])->assertStatus(429)->assertJsonPath('error.code', 'write_in_progress');
    $lock->release();
    ApiIdempotencyKey::query()->update(['state' => ApiIdempotencyState::Processing->value, 'response' => null, 'status' => null]);
    $put($rows, ['Idempotency-Key' => 'receipt-1'])->assertStatus(409)->assertJsonPath('error.code', 'in_progress');
    $put([['sku' => 'SKU-7', 'delta' => 1]])->assertOk()->assertJsonPath('items.0.result', 'invalid');

    // prices.write: the final price follows the price rules, history says «API»; a group price; strings only.
    PriceRule::factory()->markupPercent(10)->create();
    $group = CustomerGroup::factory()->create(['code' => 'api-opt']);
    Product::factory()->create(['sku' => 'PRICE-1', 'base_price' => '100.00']);
    [, $priceValue] = $tokens->create($admin, ['name' => 'Цены', 'abilities' => ['prices.read', 'prices.write']]);
    $results = apiCall($this, 'PUT', 'prices', $priceValue, ['items' => [
        ['sku' => 'PRICE-1', 'price' => '200.00'],
        ['sku' => 'PRICE-1', 'price' => '150', 'group' => 'api-opt'],
        ['sku' => 'PRICE-1', 'price' => '200.001'],
        ['sku' => 'PRICE-1', 'price' => 200],
    ]])->assertOk();
    $product = Product::query()->where('sku', 'PRICE-1')->firstOrFail();
    expect(array_column($results->json('items'), 'result'))->toBe(['ok', 'ok', 'invalid', 'invalid'])
        ->and($product->base_price)->toBe('200.00')->and($product->final_price)->toBe('220.00')
        ->and(PriceHistory::query()->where('field', 'base_price')->where('product_id', $product->id)->latest('id')->firstOrFail()->source)->toBe(PriceChangeSource::Api)
        ->and(ProductPriceTier::query()->where('customer_group_id', $group->id)->value('price'))->toBe('150.00');

    // The 61st read of a minute: 429 with Retry-After; a server error shows nothing even with debug on.
    $this->travel(2)->minutes();

    foreach (range(1, 60) as $read) {
        apiCall($this, 'GET', 'ping', $priceValue)->assertOk();
    }

    apiCall($this, 'GET', 'ping', $priceValue)->assertStatus(429)->assertHeader('Retry-After');
    config(['app.debug' => true]);
    app()->bind(ApiOrderReader::class, fn () => throw new RuntimeException('SELECT secret FROM '.base_path()));
    $this->travel(2)->minutes();
    $broken = apiCall($this, 'GET', 'orders', $ordersValue)->assertStatus(500)->getContent();
    expect($broken)->not->toContain('RuntimeException')->not->toContain('SELECT')->not->toContain('trace');

    // Revoked: the next request is 401; the journals hold no token value, bodies or SKUs.
    $tokens->revoke($admin, ApiToken::query()->findOrFail($ordersToken->id));
    apiCall($this, 'GET', 'orders', $ordersValue)->assertStatus(401);
    $audit = AdminAuditEntry::query()->whereIn('action', [AuditAction::ApiTokenCreated->value, AuditAction::ApiTokenRevoked->value])->get();
    expect($audit->pluck('action')->unique()->values()->all())->toContain(AuditAction::ApiTokenCreated->value, AuditAction::ApiTokenRevoked->value)
        ->and((string) json_encode($audit->toArray()))->not->toContain($ordersValue)->not->toContain($stockValue)
        ->and(ApiRequest::query()->count())->toBeGreaterThan(0)
        ->and((string) json_encode(ApiRequest::query()->get()->toArray()))->not->toContain('SKU-')->not->toContain($ordersValue)->not->toContain('200.00');
});

/**
 * Acceptance scenario 57 (TZ 14): exchange, a source → automatic import → safeguards → order export.
 */
it('runs scenario 57: the exchange from switched off to the order export', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    exchangeOn(['exchange_enabled' => false, 'exchange_import_enabled' => false, 'exchange_seen' => false], ['inside.example.test' => ['10.1.2.3']]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $writer = app(IntegrationSettingsWriter::class);
    $alerts = fn (): int => Mail::sent(ExchangeAlertMail::class)->count();

    // Off: the command ends without a request.
    Http::fake();
    $this->artisan('shop:integrations')->assertSuccessful();
    Http::assertNothingSent();

    // «Обмен» and «Автоимпорт» on; bad addresses are not saved.
    $writer->save($admin, ['exchange_enabled' => true, 'exchange_import_enabled' => true]);
    $sources = app(ExchangeSources::class);
    $data = ['name' => '1С: остатки', 'kind' => 'url', 'format' => 'xlsx', 'schedule' => 'hourly'];

    foreach (['http://files.example.test/stock.xlsx', 'sftp://files.example.test/stock.xlsx', 'https://inside.example.test/stock.xlsx', 'https://10.0.0.1/stock.xlsx'] as $bad) {
        expect(fn () => $sources->create($admin, $data + ['url' => $bad]))->toThrow(ValidationException::class);
    }

    $source = $sources->create($admin, $data + ['url' => 'https://files.example.test/stock.xlsx']);

    $products = collect(range(1, 10))->map(fn (int $n): Product => Product::factory()->create(['sku' => 'A-'.$n, 'stock_qty' => 5, 'base_price' => '100.00']));
    $stocks = fn (): array => $products->map(fn (Product $p): ?int => $p->refresh()->stock_qty)->all();
    $rows = fn (int $stock, string|int $price = 100): array => array_map(fn (int $n): array => ['A-'.$n, $stock, $price], range(1, 10));
    $body = xlsxBody($rows(5));
    $etag = '"v0"';
    // A broken server, a hostile answer or a file, as the step needs.
    $server = null;
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use (&$body, &$etag, &$server) {
        if ($server !== null) {
            return $server($request);
        }

        return $request->header('If-None-Match') === [$etag]
            ? Http::response('', 304)
            : Http::response($body, 200, ['ETag' => $etag]);
    });

    // The sample is loaded and the columns are matched in the wizard; every hour.
    $sample = $sources->sample($admin, $source);
    Livewire::withQueryParams(['import' => $sample->id])->test(CreateImport::class)
        ->set('mapping', [0 => 'sku', 1 => 'stock', 2 => 'price'])
        ->call('saveMapping')
        ->assertHasNoErrors();
    $source->refresh();
    expect($source->mapping_headers)->toBe(['Артикул', 'Остаток', 'Цена'])->and($source->schedule->value)->toBe('hourly')
        ->and(Import::query()->count())->toBe(0);

    // The command by schedule: an import without an author, «prices and stock only».
    $body = xlsxBody([...$rows(7, 110), ['NEW-9', 1, 10]]);
    $etag = '"v1"';
    $run = function () use ($source): void {
        $this->travel(1)->hours();
        $this->artisan('shop:integrations')->assertSuccessful();
        $source->refresh();
    };
    $run();
    $import = Import::query()->sole();
    expect($import->user_id)->toBeNull()->and($import->mode)->toBe(ImportMode::PricesStock)->and($import->exchange_source_id)->toBe($source->id)
        ->and($stocks())->toBe(array_fill(0, 10, 7))->and((string) $products[0]->base_price)->toBe('110.00')
        ->and(Product::query()->where('sku', 'NEW-9')->exists())->toBeFalse()
        ->and($import->issues()->where('message', __('integrations.exchange.notes.unknown_sku'))->count())->toBe(1)
        ->and(StockMovement::query()->where('source_id', $import->id)->where('comment', 'Обмен: 1С: остатки')->count())->toBe(10);

    // Unchanged: the same ETag, then the same content under another one.
    $run();
    $etag = '"v2"';
    $run();
    expect(Import::query()->count())->toBe(1)->and(ExchangeRun::query()->where('state', ExchangeRunState::Unchanged->value)->count())->toBe(2);

    // Four suspicious files: each waits for a decision, changes nothing and sends one notice.
    $noStock = ImportFiles::xlsx(['Товары' => [['Артикул', 'Цена'], ['A-1', '110']]]);
    $suspicious = [
        'no_rows' => xlsxBody([]),
        'columns_changed' => (string) file_get_contents($noStock),
        'too_many_errors' => xlsxBody([...array_slice($rows(6, 110), 0, 7), ['A-8', 'x', 110], ['A-9', 'x', 110], ['A-10', 'x', 110]]),
        'too_many_zeros' => xlsxBody(array_map(fn (int $n): array => ['A-'.$n, $n <= 8 ? 0 : 7, 110], range(1, 10))),
    ];
    @unlink($noStock);
    $halted = null;

    foreach ($suspicious as $code => $file) {
        $sent = $alerts();
        $body = $file;
        $etag = '"'.$code.'"';
        $run();
        $halted = Import::query()->latest('id')->firstOrFail();
        expect($halted->status)->toBe(ImportStatus::AwaitingDecision)->and($halted->analysis['exchange']['halt'])->toBe($code)
            ->and($stocks())->toBe(array_fill(0, 10, 7))->and($alerts())->toBe($sent + 1);

        // Nothing new starts while it waits.
        $count = Import::query()->count();
        $run();
        expect(Import::query()->count())->toBe($count)->and($alerts())->toBe($sent + 1);

        if ($code !== 'too_many_zeros') {
            app(ExchangeImports::class)->reject($admin, $halted);
        }
    }

    app(ExchangeImports::class)->runAnyway($admin, $halted, app(ImportRunner::class));
    expect($stocks())->toBe([0, 0, 0, 0, 0, 0, 0, 0, 7, 7]);

    // A price that tripled: the row is skipped, the others are applied.
    Product::query()->update(['stock_qty' => 5]);
    $body = xlsxBody([['A-1', 3, 330], ...array_slice($rows(3, 110), 1)]);
    $etag = '"jump"';
    $run();
    expect($stocks())->toBe([5, 3, 3, 3, 3, 3, 3, 3, 3, 3])->and((string) $products[0]->base_price)->toBe('110.00')
        ->and(Import::query()->latest('id')->firstOrFail()->issues()->where('message', __('integrations.exchange.notes.price_jump'))->count())->toBe(1);

    // A manual import while an automatic one runs is refused; the automatic one waits for a manual one.
    $queue = Queue::getFacadeRoot();
    Queue::fake();
    $body = xlsxBody($rows(4, 110));
    $etag = '"busy"';
    exchangeCheck($source);
    $auto = app(ExchangeImports::class)->running();
    expect($auto?->exchange_source_id)->toBe($source->id);
    Livewire::test(CreateImport::class)->assertSee('Идёт автоимпорт «1С: остатки»');
    $ready = ImportHarness::analyzed(ImportFiles::csv([['Артикул', 'Остаток'], ['A-1', '1']]));
    expect(fn () => app(ImportRunner::class)->start($ready, $admin))->toThrow(ImportBusyException::class);

    $auto->update(['status' => ImportStatus::Cancelled]);
    $ready->update(['status' => ImportStatus::Processing, 'last_activity_at' => now()]);
    $checked = $source->refresh()->last_checked_at->toDateTimeString();
    $this->travel(5)->minutes();
    $ready->update(['last_activity_at' => now()]);
    $count = Import::query()->count();
    $etag = '"waiting"';
    exchangeCheck($source);
    expect(Import::query()->count())->toBe($count)->and($source->refresh()->last_checked_at->toDateTimeString())->toBe($checked);
    $ready->update(['status' => ImportStatus::Cancelled]);
    // The queue runs inline again.
    Queue::swap($queue);
    $source->forceFill(['is_active' => false])->save();

    // A folder source: a file still being written is left, a finished one is imported and moved to done/.
    $folder = $sources->create($admin, ['name' => 'Папка', 'kind' => 'folder', 'format' => 'csv', 'schedule' => 'hourly']);
    $folder->forceFill(exchangeMapping())->save();
    $directory = app(ExchangePaths::class)->ensure(app(ExchangePaths::class)->folder($folder));
    file_put_contents($directory.'/stock.csv', "Артикул;Остаток;Цена\nA-1;2");
    exchangeCheck($folder);
    $this->travel(2)->minutes();
    file_put_contents($directory.'/stock.csv', csvBody([['A-1', 8, '110']]));
    $count = Import::query()->count();
    exchangeCheck($folder);
    expect(Import::query()->count())->toBe($count);
    $this->travel(2)->minutes();
    exchangeCheck($folder);
    expect($products[0]->refresh()->stock_qty)->toBe(8)->and(glob($directory.'/*.csv'))->toBe([])->and(glob($directory.'/done/*'))->toHaveCount(1);

    // CommerceML: the sample offers.xml gives stocks and two price types; a DOCTYPE is refused.
    $group = CustomerGroup::query()->where('code', 'opt')->firstOrFail();
    $offers = (string) file_get_contents(base_path('examples/exchange/offers.xml'));
    $xml = $sources->create($admin, ['name' => '1С: предложения', 'kind' => 'url', 'format' => 'commerceml', 'url' => 'https://files.example.test/offers.xml', 'schedule' => 'hourly']);
    $server = fn () => Http::response($offers);
    $offersSample = $sources->sample($admin, $xml);
    Livewire::withQueryParams(['import' => $offersSample->id])->test(CreateImport::class)
        ->set('mapping', [0 => 'sku', 1 => 'stock', 2 => 'price', 3 => 'gp:opt'])
        ->call('saveMapping')
        ->assertHasNoErrors();
    Product::query()->update(['base_price' => '100.00']);
    exchangeCheck($xml->refresh());
    expect($stocks())->toBe([5, 6, 3, 3, 3, 3, 3, 3, 3, 3])->and((string) $products[0]->base_price)->toBe('120.00')
        ->and((string) ProductPriceTier::query()->where('product_id', $products[1]->id)->where('customer_group_id', $group->id)->value('price'))->toBe('80.00');
    $server = fn () => Http::response(str_replace('?>', '?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>', $offers));
    exchangeCheck($xml->refresh());
    expect(ExchangeRun::query()->latest('id')->firstOrFail()->message_key)->toBe('integrations.exchange.errors.doctype')
        ->and($stocks())->toBe([5, 6, 3, 3, 3, 3, 3, 3, 3, 3]);

    // Three failures in a row: one notice. A redirect inside, a file over 20 MB, an archive bomb: errors, nothing applied.
    $source->forceFill(['is_active' => true, 'failures_in_row' => 0, 'auth_header_name' => 'Authorization', 'auth_header_value' => 'Bearer scenario-secret'])->save();
    $reason = function (Closure $answer) use ($source, &$server): ?string {
        $server = $answer;
        exchangeCheck($source->refresh());

        return ExchangeRun::query()->latest('id')->firstOrFail()->message_key;
    };
    $sent = $alerts();

    foreach (range(1, 3) as $attempt) {
        expect($reason(fn () => Http::response('', 500)))->toBe('integrations.exchange.errors.http_status');
    }

    expect($alerts())->toBe($sent + 1)
        ->and($reason(fn () => Http::response('', 302, ['Location' => 'https://127.0.0.1/x'])))->toBe('integrations.exchange.errors.redirect_address')
        ->and($reason(fn () => Http::response(str_repeat('a', 20 * 1024 * 1024 + 1))))->toBe('integrations.exchange.errors.too_big');

    app(IntegrationSettings::class)->fill(['exchange_max_unpacked_mb' => 1])->save();
    $bomb = ImportHarness::zip(['xl/workbook.xml' => str_repeat('0', 4_000_000)]);
    expect($reason(fn () => Http::response((string) file_get_contents($bomb))))->toBe('integrations.exchange.errors.not_a_table');
    @unlink($bomb);

    // A redirect to another host does not get the authorization header.
    $headers = [];
    $reason(function (Request $request) use (&$headers, &$body) {
        $headers[$request->url()] = $request->header('Authorization');

        return str_contains($request->url(), 'files.example.test')
            ? Http::response('', 302, ['Location' => 'https://cdn.example.org/stock.xlsx'])
            : Http::response($body);
    });
    expect($headers['https://files.example.test/stock.xlsx'])->toBe(['Bearer scenario-secret'])
        ->and($headers['https://cdn.example.org/stock.xlsx'])->toBe([])
        ->and((string) json_encode(ExchangeRun::query()->get()))->not->toContain('scenario-secret')->not->toContain('files.example.test');

    // The order export, Excel: «Выгрузить сейчас» puts the confirmed orders into «Выгрузки».
    $writer->save($admin, ['exchange_orders_enabled' => true]);
    $certificate = GiftCertificate::factory()->create();
    $order = Order::factory()->create([
        'status' => OrderStatus::Confirmed, 'customer_name' => 'Ирина Уникальная', 'customer_phone' => '+79990002233',
        'items_total' => '1500.01', 'delivery_price' => '300.00', 'promo_code' => 'SALE', 'promo_discount' => '150.01', 'manual_discount' => '10.00', 'total' => '1640.00',
    ]);
    $order->forceFill(['certificate_amount' => '500.33', 'gift_certificate_id' => $certificate->id])->save();
    OrderItem::factory()->create(['order_id' => $order->id, 'sku' => 'A-1', 'price' => '500.01', 'qty' => 1, 'total' => '500.01', 'promo_discount' => '50.01']);
    $bundle = OrderItem::factory()->create(['order_id' => $order->id, 'sku' => 'SET', 'price' => '1000.00', 'qty' => 1, 'total' => '1000.00', 'promo_discount' => '100.00']);
    $bundle->forceFill(['is_bundle' => true])->save();
    (new OrderItemComponent)->forceFill(['order_item_id' => $bundle->id, 'sku' => 'PART', 'name' => 'Часть', 'unit' => 'шт', 'unit_qty' => 1, 'qty' => 1, 'amount' => '1000.00', 'position' => 0])->save();
    $new = Order::factory()->create(['status' => OrderStatus::New]);
    $other = Order::factory()->withItems()->create(['status' => OrderStatus::Confirmed]);

    $export = function (): ?Export {
        $this->travel(2)->minutes();
        $before = (int) Export::query()->max('id');
        Livewire::test(ListExchangeSources::class)->callAction('export_orders');

        return Export::query()->where('id', '>', $before)->first();
    };
    $file = fn (Export $export): string => Storage::disk(ExportManager::DISK)->path((string) $export->file_path);
    $excel = $export();
    expect($excel->type)->toBe(ExportType::Orders)->and($excel->status)->toBe(ExportStatus::Completed);
    Livewire::test(ListExports::class)->assertCanSeeTableRecords([$excel]);
    $numbers = array_values(array_unique(array_column(array_slice(xlsxRows($file($excel)), 1), 0)));
    expect($numbers)->toEqualCanonicalizing([$order->number, $other->number])->not->toContain($new->number);

    // CommerceML: the order with a discount, a promo code, a certificate, a bundle and delivery adds up to the kopeck.
    $writer->save($admin, ['exchange_orders_format' => 'commerceml']);
    $order->touch();
    $documents = commerceMlDocuments((string) file_get_contents($file($export())));
    expect($documents)->toHaveCount(1)
        ->and($documents[0]['total'])->toBe('1139.67')
        ->and(array_sum(array_map(fn (array $line): int => Money::fromRubles($line['total']), $documents[0]['lines'])))->toBe(113967)
        ->and($documents[0]['buyer'])->toBe('Розничный покупатель');

    // Only what changed; a cancelled order goes again with «Отменён», a deleted one with the deletion mark.
    expect($export())->toBeNull();
    $order->update(['status' => OrderStatus::Cancelled]);
    $other->delete();
    $byNumber = array_column(commerceMlDocuments((string) file_get_contents($file($export()))), null, 'number');
    expect(array_keys($byNumber))->toEqualCanonicalizing([$order->number, $other->number])
        ->and($byNumber[$order->number]['requisites']['Отменён'])->toBe('true')
        ->and($byNumber[$other->number]['requisites']['ПометкаУдаления'])->toBe('true');
});

it('runs scenario 58: a tag, a rule, once per request and the limits', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    Http::preventStrayRequests();
    fakeTelegramSend();
    notif();
    desk(['manager_field_enabled' => true]);
    sales(['min_order_amount' => 0]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $writer = app(IntegrationSettingsWriter::class);
    $unit = sellable(['sku' => 'BIG', 'name' => 'Шкаф', 'base_price' => '5000.00', 'stock_qty' => 1000]);
    $checkout = function (int $qty) use ($unit): Order {
        $cart = cartWith($unit->refresh());
        $cart->items()->update(['qty' => $qty]);

        return app(OrderService::class)->createFromCart($cart, checkoutData('kurerskaia-dostavka'))->refresh();
    };
    $mails = fn (): Collection => app('mail.manager')->mailer()->getSymfonyTransport()->messages()
        ->map(fn (SentMessage $sent): Email => $sent->getOriginalMessage());
    $mailsTo = fn (string $address): Collection => $mails()->filter(fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === $address)->values();
    $text = fn (Email $mail): string => $mail->getSubject().' '.$mail->getHtmlBody();
    $exportHeader = function () use ($admin): array {
        $export = app(ExportManager::class)->request(ExportType::Orders, [], $admin);

        return xlsxRows(Storage::disk(ExportManager::DISK)->path((string) $export->file_path));
    };

    // Everything off: no «Метки» column, a checkout queues no rule and costs what it did.
    $queue = Queue::getFacadeRoot();
    $cost = function () use ($checkout): array {
        Queue::fake();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $checkout(1);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$queries, array_keys(Queue::pushedJobs())];
    };
    $cost();
    [$before, $jobs] = $cost();
    $waiting = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_telegram', 'to' => 'chat']]);
    [$after, $jobsAfter] = $cost();
    expect($after)->toBe($before)->and($jobsAfter)->toBe($jobs)->not->toContain(RunAutomationRule::class)
        ->and(AutomationRun::query()->count())->toBe(0);
    $waiting->delete();
    Queue::swap($queue);
    Order::query()->delete();
    Livewire::test(ListOrders::class)->assertTableColumnHidden('tag_list')->assertTableFilterHidden('tags');
    Livewire::test(ListCustomers::class)->assertTableColumnHidden('tag_list')->assertTableFilterHidden('tags');

    // «Метки» on: a tag of an order, two orders tagged by the bulk action, the filter and the export.
    $writer->save($admin, ['tags_enabled' => true]);
    Livewire::test(ManageTags::class)->callAction('create', ['kind' => 'order', 'name' => 'Крупный', 'tone' => 'warning', 'position' => 1])->assertHasNoActionErrors();
    $tag = Tag::query()->sole();
    $buyer = Customer::factory()->create(['email_verified_at' => now()]);
    [$first, $second, $third] = [$checkout(1), $checkout(1), $checkout(1)];
    $first->forceFill(['customer_id' => $buyer->id])->save();
    Livewire::test(ListOrders::class)
        ->callTableBulkAction('tags', [$first, $second], ['operation' => 'put', 'tag_ids' => [$tag->id]])
        ->filterTable('tags', [$tag->id])
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCanNotSeeTableRecords([$third]);
    $rows = $exportHeader();
    expect($rows[0])->toContain('Метки')->and(array_filter($rows, fn (array $row): bool => in_array('Крупный', $row, true)))->toHaveCount(2);

    // Neither the account of the buyer nor the letters show the tag.
    app(OrderService::class)->changeStatus($first->refresh(), OrderStatus::Confirmed, $admin);
    signInCustomer($this, $buyer);
    $this->get(route('customer.orders.show', $first->uuid))->assertOk()->assertSee($first->number)->assertDontSee('Крупный');
    auth('customer')->logout();
    $letters = $mailsTo('ivan@example.com');
    expect($letters)->not->toBeEmpty()->and($letters->map($text)->implode(' '))->not->toContain('Крупный');
    $this->actingAs($admin);
    // From here on the only messages of the work chat are those of the rules.
    Queue::fake([SendOrderNotifications::class]);

    // «Правила» on: the rule for a big order, turns of two.
    $writer->save($admin, ['automation_enabled' => true]);
    [$anna, $boris] = [User::factory()->create(['name' => 'Анна']), User::factory()->create(['name' => 'Борис'])];
    $data = [
        'name' => 'Крупный заказ',
        'trigger' => 'order_total_reached',
        'conditions' => ['total_from' => '50000'],
        'actions' => [
            ['type' => 'notify_telegram', 'to' => 'chat'],
            ['type' => 'add_tag', 'tag_id' => $tag->id],
            ['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$anna->id, $boris->id]],
        ],
        'is_active' => true,
    ];
    $rules = app(AutomationRules::class);
    expect(fn () => $rules->create(staffWith(['automation_rules.manage']), $data))->toThrow(ValidationException::class);

    foreach ([
        ['type' => 'notify_email', 'to' => 'shop', 'email' => 'out@example.net'],
        ['type' => 'notify_email', 'to' => 'out@example.net'],
    ] as $outside) {
        expect(fn () => $rules->create($admin, ['actions' => [$outside]] + $data))->toThrow(ValidationException::class);
    }

    Livewire::test(CreateAutomationRule::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
    $big = AutomationRule::query()->sole();

    // 60 000: a message without the buyer, the tag, the manager and the line of the history.
    $chat = fn (): array => array_values(array_filter(
        array_map(fn (array $call): string => (string) json_encode($call, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), telegramCalls()['sendMessage'] ?? []),
        fn (string $call): bool => str_contains($call, 'Крупный заказ'),
    ));
    $large = $checkout(12);
    expect($chat())->toHaveCount(1)
        ->and($chat()[0])->toContain($large->number)
        ->not->toContain('900')->not->toContain('123-45-67')->not->toContain('ivan@example.com')->not->toContain('Тестов')->not->toContain('Тестоград')->not->toContain('Примерная')
        ->and($large->tags()->pluck('name')->all())->toBe(['Крупный'])
        ->and($large->manager_id)->toBe($anna->id);
    Livewire::test(ViewOrder::class, ['record' => $large->uuid])->assertSee('Правило «Крупный заказ»');

    // 40 000 is left alone; after an edit to 55 000 the rule fires once. Whoever edits takes the order (RP-12),
    // so the manager of the edited one stays.
    $small = $checkout(8);
    expect(runOf($big, $small->id))->toBeNull()->and($small->manager_id)->toBeNull()->and($small->tags()->count())->toBe(0);
    saveEdit($small, withQty($small, $unit->refresh(), 11), $admin);
    saveEdit($small, withQty($small, $unit->refresh(), 12), $admin);
    expect($small->refresh()->tags()->count())->toBe(1)->and($chat())->toHaveCount(2)
        ->and(AutomationRun::query()->where('subject_id', $small->id)->count())->toBe(1)
        ->and($small->manager_id)->toBe($admin->id)
        ->and(runOf($big, $small->id)->results[2]['code'])->toBe('already_set')
        ->and($big->refresh()->round_robin_cursor)->toBe($anna->id);

    // A repeat of the job and of the events does nothing.
    $done = fn (): array => [AutomationRun::query()->count(), count($chat()), DB::table('order_tag')->count(), OrderChange::query()->where('field', 'automation')->count(), $big->refresh()->fired_count, $big->round_robin_cursor];
    $state = $done();
    app()->call([new RunAutomationRule($big->id, 'order_total_reached', 'order', $large->id, 'total'), 'handle']);
    app(AutomationDispatcher::class)->orderCreated($large);
    app(AutomationDispatcher::class)->orderChanged($large);
    expect($done())->toBe($state);

    // The next big order gets the second manager.
    expect($checkout(12)->manager_id)->toBe($boris->id);

    // The assignment changes the order but starts neither «sum from» nor «status» again.
    $assign = automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'user', 'user_id' => $anna->id]]);
    $sum = automationRule(AutomationTrigger::OrderTotalReached, [['type' => 'notify_email', 'to' => 'shop']], ['total_from' => '1.00']);
    $status = automationRule(AutomationTrigger::OrderStatusChanged, [['type' => 'notify_email', 'to' => 'shop']], ['statuses' => ['new']]);
    $plain = $checkout(1);
    expect($plain->manager_id)->toBe($anna->id)
        ->and(AutomationRun::query()->where('subject_id', $plain->id)->pluck('automation_rule_id')->sort()->values()->all())->toBe([$assign->id, $sum->id])
        ->and(runOf($status))->toBeNull();
    AutomationRule::query()->whereKey([$assign->id, $sum->id, $status->id])->get()->each->delete();
    AutomationRuleIndex::forget();

    // An order cancelled before the job ran is not a new one any more.
    $new = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']], [], ['name' => 'Новый заказ']);
    $inline = Queue::getFacadeRoot();
    Queue::fake([RunAutomationRule::class, SendOrderNotifications::class]);
    $cancelled = $checkout(1);
    app(OrderService::class)->changeStatus($cancelled, OrderStatus::Cancelled, $admin);
    app()->call([Queue::pushed(RunAutomationRule::class)->first(), 'handle']);
    Queue::swap($inline);
    expect(runOf($new)->result)->toBe(AutomationRunResult::Skipped)
        ->and(AutomationRunResource::details(runOf($new)))->toContain('условия не подошли на момент выполнения');
    $new->delete();
    AutomationRuleIndex::forget();

    // The outer loop: the receiver of the webhook writes the stock back through the API, once a day per unit.
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3, 'stock_tracking' => true]);
    $inline = Queue::getFacadeRoot();
    webhooksOn();
    $endpoint = webhookEndpoint();
    Queue::swap($inline);
    Queue::fake([SendOrderNotifications::class, DeliverWebhook::class, CollectStockWebhooks::class]);
    apiOn();
    [, $token] = apiToken([ApiAbility::StockWrite]);
    $loop = automationRule(AutomationTrigger::LowStock, [['type' => 'send_webhook', 'endpoint_id' => $endpoint->id]]);
    sellable(['sku' => 'LOOP', 'stock_qty' => 9]);

    foreach (range(1, 3) as $round) {
        apiCall($this, 'PUT', 'stock', $token, ['items' => [['sku' => 'LOOP', 'stock' => 1]]])->assertOk();
        apiCall($this, 'PUT', 'stock', $token, ['items' => [['sku' => 'LOOP', 'stock' => 9]]])->assertOk();
    }

    // The API request signs nobody in; the admin goes on.
    $this->actingAs($admin);
    expect(AutomationRun::query()->where('automation_rule_id', $loop->id)->count())->toBe(1)
        ->and(WebhookDelivery::query()->where('event', WebhookEvent::AutomationFired->value)->count())->toBe(1);
    $loop->delete();
    AutomationRuleIndex::forget();

    // «Мало на складе → письмо»: an import lowers 120 units, one message with 50 of them and the rest counted.
    $keeper = User::factory()->create(['email' => 'keeper@example.com']);
    $low = automationRule(AutomationTrigger::LowStock, [['type' => 'notify_email', 'to' => 'staff', 'user_ids' => [$keeper->id]]], [], ['name' => 'Склад']);
    $lower = function (string $prefix, int $count) use ($admin): void {
        $category = Category::factory()->create();
        Product::factory()->count($count)->inCategory($category)->sequence(fn (Sequence $sequence): array => ['sku' => $prefix.($sequence->index + 1)])->create(['stock_qty' => 10]);
        $file = ImportFiles::csv([['Артикул', 'Остаток'], ...array_map(fn (int $n): array => [$prefix.$n, '1'], range(1, $count))]);
        ImportHarness::run(ImportHarness::analyzed($file, ['mode' => ImportMode::PricesStock, 'user_id' => $admin->id]));
    };
    $lower('B-', 120);
    expect($mailsTo('keeper@example.com'))->toHaveCount(0)->and($low->refresh()->fired_count)->toBe(120);
    $this->artisan('shop:integrations')->assertSuccessful();
    expect($mailsTo('keeper@example.com'))->toHaveCount(1)
        ->and(substr_count($text($mailsTo('keeper@example.com')[0]), 'арт. B-'))->toBe(50)
        ->and($text($mailsTo('keeper@example.com')[0]))->toContain(__('automation.notice.more', ['count' => 70]));

    // 300 units: 200 runs, then an hour of pause and one notice to the owner.
    $this->travel(2)->hours();
    $lower('C-', 300);
    $paused = fn (): int => $mailsTo('shop@example.com')->filter(fn (Email $mail): bool => str_contains($text($mail), 'приостановлено'))->count();
    expect($low->refresh()->fired_count)->toBe(320)
        ->and($low->paused_until?->equalTo(now()->addHour()))->toBeTrue()
        ->and(AutomationRun::query()->where('automation_rule_id', $low->id)->where('result', AutomationRunResult::Done->value)->count())->toBe(320)
        ->and($paused())->toBe(1);
    $this->artisan('shop:integrations')->assertSuccessful();
    expect($mailsTo('keeper@example.com'))->toHaveCount(2)
        ->and($text($mailsTo('keeper@example.com')[1]))->toContain(__('automation.notice.more', ['count' => 150]))
        ->and($paused())->toBe(1);
    $low->delete();
    AutomationRuleIndex::forget();

    // A switched off staff member is skipped in the turns.
    $boris->forceFill(['is_active' => false])->save();
    expect([$checkout(12)->manager_id, $checkout(12)->manager_id])->toBe([$anna->id, $anna->id]);

    // An approved wholesale application: the tag of the customer and a letter to the staff member.
    $vip = customerTag('Опт: новый');
    $wholesale = automationRule(AutomationTrigger::WholesaleCustomer, [
        ['type' => 'add_tag', 'tag_id' => $vip->id],
        ['type' => 'notify_email', 'to' => 'staff', 'user_ids' => [$keeper->id]],
    ], ['stage' => 'approved']);
    $applicant = Customer::factory()->create(['email_verified_at' => now()]);
    $applications = app(WholesaleApplicationService::class);
    $application = $applications->submit($applicant, ['company_name' => 'ООО Ромашка', 'inn' => '7707083893', 'contact_name' => 'Иван', 'phone' => '+79001234567'], '127.0.0.1', 'Pest');
    $sent = $mailsTo('keeper@example.com')->count();
    $applications->approve($application, CustomerGroup::factory()->create(), $admin);
    expect(runOf($wholesale)->result)->toBe(AutomationRunResult::Done)
        ->and($applicant->tags()->pluck('name')->all())->toBe(['Опт: новый'])
        ->and($mailsTo('keeper@example.com'))->toHaveCount($sent + 1);

    // «Проверить на заказе» says what would happen and does nothing.
    $untouched = $checkout(1);
    $state = [...$done(), $untouched->manager_id, $untouched->tags()->count()];
    Livewire::test(ListAutomationRules::class)->callTableAction('check', $big, ['number' => $large->number])->assertNotified();
    Livewire::test(ListAutomationRules::class)->callTableAction('check', $big, ['number' => $untouched->number])->assertNotified();
    expect(app(RuleRunner::class)->preview($big->refresh(), $large->refresh())['actions'])->toHaveCount(3)
        ->and(app(RuleRunner::class)->preview($big, $untouched->refresh())['failed'])->toBe(['total_from'])
        ->and([...$done(), $untouched->refresh()->manager_id, $untouched->tags()->count()])->toBe($state);

    // The tag of the rule is deleted: its action is skipped, the list warns.
    app(Tags::class)->delete($admin, $tag);
    Livewire::test(ListAutomationRules::class)->assertSee(__('automation.codes.recipient_not_found'));
    $last = $checkout(12);
    expect(array_column(runOf($big, $last->id)->results, 'code'))->toBe(['queued', 'recipient_not_found', 'manager_assigned'])
        ->and(runOf($big, $last->id)->result)->toBe(AutomationRunResult::Partial);
});

it('scenario 58, MySQL: two orders at once get different managers', function (): void {
    automationOn();
    desk(['manager_field_enabled' => true]);
    [$first, $second] = User::factory()->count(2)->create()->all();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$first->id, $second->id]]]);
    [$one, $two] = Order::factory()->order()->count(2)->create()->all();

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderCreated, 'order', $one->id, 'created');
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'automation', (string) $rule->id, (string) $two->id, 'order_created', 'created'], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();
    DB::commit();
    $child->wait();

    expect($child->getErrorOutput())->toBe('')
        ->and(Order::query()->find($one->id)->manager_id)->toBe($first->id)
        ->and(Order::query()->find($two->id)->manager_id)->toBe($second->id);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    cleanExchangeFolders();

    if (DB::getDriverName() === 'mysql' && $this->committedFixtures) {
        Artisan::call('migrate:fresh');
    }
});

it('scenario 56, MySQL: a checkout at the same time as an API write loses neither change', function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    apiOn();
    [$token] = apiToken([ApiAbility::StockWrite]);
    $product = Product::factory()->create(['sku' => 'SC56', 'stock_qty' => 5]);
    $order = variantOrder(OrderType::Order, $product, null, 2);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(StockService::class)->deductForOrder($order);
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'api-stock', (string) $token->id, 'SC56', '10'], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();
    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(10)
        ->and(StockMovement::query()->orderBy('id')->get()->map(fn (StockMovement $m): array => [$m->stock_before, $m->stock_after])->all())
        ->toBe([[5, 3], [3, 10]]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
