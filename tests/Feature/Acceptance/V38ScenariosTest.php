<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Enums\WebhookEvent;
use App\Enums\WebhookFailure;
use App\Jobs\DeliverWebhook;
use App\Jobs\SendOrderNotifications;
use App\Jobs\SendWebhookAlert;
use App\Models\AdminAuditEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookStockMark;
use App\Services\Import\HostResolver;
use App\Services\Integrations\IntegrationSettingsWriter;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockService;
use App\Settings\NotificationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeHostResolver;

require_once __DIR__.'/../../Support/order_edit.php';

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

    // 36 hours without success and more than twenty failures: the address is switched off with one notice.
    $notifications = app(NotificationSettings::class);
    $notifications->notify_shop_email = true;
    $notifications->notify_emails = ['owner@example.test'];
    $notifications->save();
    $endpoint->forceFill(['paused_until' => null, 'pause_step' => 0, 'failures_since_success' => 19, 'failing_since' => now()->subHours(36), 'slow_in_row' => 0])->save();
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
