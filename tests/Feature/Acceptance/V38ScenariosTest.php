<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\ApiIdempotencyState;
use App\Enums\AuditAction;
use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Enums\CategoryAccessMode;
use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\ContractPriceMode;
use App\Enums\ExchangeRunState;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PriceChangeSource;
use App\Enums\PriceSource;
use App\Enums\PromoType;
use App\Enums\QuickOrderLineStatus;
use App\Enums\QuickOrderUploadStatus;
use App\Enums\StockDisplay;
use App\Enums\VerificationPurpose;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Enums\WebhookEvent;
use App\Enums\WebhookFailure;
use App\Exceptions\CompanyException;
use App\Exceptions\ImportBusyException;
use App\Exceptions\SalesException;
use App\Filament\Pages\Debts;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Automation\AutomationRules\Pages\CreateAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\ListAutomationRules;
use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\ListExchangeSources;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\PriceLists\Pages\CreatePriceList;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Filament\Resources\PriceLists\Pages\ListPriceLists;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Jobs\AssignOrderManagers;
use App\Jobs\CollectStockWebhooks;
use App\Jobs\DeliverWebhook;
use App\Jobs\ProcessQuickOrderFile;
use App\Jobs\RunAutomationRule;
use App\Jobs\SendCreditDigest;
use App\Jobs\SendCreditReminder;
use App\Jobs\SendOrderNotifications;
use App\Jobs\SendWebhookAlert;
use App\Livewire\Storefront\CheckoutForm;
use App\Livewire\Storefront\QuickOrder;
use App\Mail\CompanyInvitationMail;
use App\Mail\ExchangeAlertMail;
use App\Models\AdminAuditEntry;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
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
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\PriceRule;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\QuickOrderUpload;
use App\Models\StockMovement;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookStockMark;
use App\Services\Access\ViewerContext;
use App\Services\Automation\AutomationDispatcher;
use App\Services\Automation\AutomationRuleIndex;
use App\Services\Automation\AutomationRules;
use App\Services\Automation\RuleRunner;
use App\Services\B2b\Credit\CreditAccounts;
use App\Services\B2b\Credit\CreditService;
use App\Services\B2b\Credit\DebtsExport;
use App\Services\B2b\PriceLists\PriceListImporter;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartService;
use App\Services\Cart\QuickOrderResolver;
use App\Services\Cart\QuickOrderUploads;
use App\Services\Catalog\CatalogVersion;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Services\Customers\Companies\CompanyMemberService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\WholesaleApplicationService;
use App\Services\Discounts\DiscountRuleRepository;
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
use App\Services\Orders\PaymentSummary;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceResolver;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Sales\CheckoutMethods;
use App\Services\Stock\StockService;
use App\Services\Tags\Tags;
use App\Settings\B2bSettings;
use App\Settings\IntegrationSettings;
use App\Settings\NotificationSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

require_once __DIR__.'/../../Support/order_edit.php';
require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/telegram_staff.php';
require_once __DIR__.'/../../Support/feeds.php';
require_once __DIR__.'/../../Support/variant_storefront.php';
require_once __DIR__.'/../../Support/companies.php';
require_once __DIR__.'/../../Support/admin_outline.php';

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

/**
 * Acceptance scenario 59 (TZ 14), contract prices and the quick order: a buyer's price list, its two modes, the quick order.
 *
 * The scenario says «одна количество поднято до кратности»: the shop has no minimum quantity or multiple of a unit, a
 * quantity is 1…999 and the stock. The closest real behaviour is used: a line over the limit of 999 is brought to 999
 * with a note (D-416).
 */
it('runs scenario 59: contract prices and the quick order', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    Http::preventStrayRequests();
    Storage::fake('local');
    $this->withoutVite();
    resetFormGuard();
    sales(['min_order_amount' => 0, 'stock_tracking' => true, 'stock_display' => StockDisplay::Exact]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    // The catalog: 40 positions of the price list, one more, and Anna of «Опт» (10 % off).
    $opt = CustomerGroup::factory()->discount(10)->create(['name' => 'Опт']);
    $category = Category::factory()->create(['slug' => 'dogovor']);
    /** @var list<Product> $listed */
    $listed = array_map(fn (int $i): Product => Product::factory()->inCategory($category)->create([
        'sku' => sprintf('D-%02d', $i), 'name' => "Позиция {$i}", 'slug' => "poziciya-{$i}", 'base_price' => '1000.00', 'stock_qty' => 5000,
    ]), range(1, 40));
    $unlisted = Product::factory()->inCategory(Category::factory()->create())->create(['sku' => 'FREE', 'slug' => 'svobodnaya', 'name' => 'Свободная', 'base_price' => '1000.00', 'stock_qty' => 5000]);
    [$fixed, $equal, $tierOne, $tierTwo, $together] = [$listed[0], $listed[1], $listed[2], $listed[3], $listed[4]];
    gpTier($fixed, $opt, 1, '850.00');
    gpTier($equal, $opt, 1, '850.00');
    $anna = makeCustomer(['customer_group_id' => $opt->id, 'name' => 'Анна', 'email' => 'anna@example.test']);
    $resolver = app(PriceResolver::class);
    $viewer = app(ViewerContext::class);
    $asAnna = function (Product|ProductVariant $unit, int $qty = 1) use ($resolver, $opt, $anna): array {
        $price = $resolver->resolve($unit, app(ContractPrices::class)->apply($opt, $anna->refresh()), $qty);

        return [$price->unitPrice, $price->source];
    };
    $snapshot = function () use ($resolver, $opt, $listed, $unlisted, $anna): array {
        $prices = [];

        foreach ([CustomerGroup::guest(), CustomerGroup::retail(), $opt] as $group) {
            foreach ([...$listed, $unlisted] as $product) {
                foreach ([1, 10] as $qty) {
                    $price = $resolver->resolve($product, app(ContractPrices::class)->apply($group, $anna->refresh()), $qty);
                    $prices[] = [$price->unitPrice, $price->source->value];
                }
            }
        }

        return $prices;
    };

    // Everything off: the prices are those of the shop even with a list assigned by hand; no quick order, no companies.
    $before = $snapshot();
    $early = contractList([[$fixed, 1, '1.00']], $anna);
    expect($snapshot())->toBe($before)->and(app(B2bSettings::class)->companies_enabled)->toBeFalse();
    signInCustomer($this, $anna);
    $this->get('/quick-order')->assertNotFound();
    $early->delete();
    nextRequest();

    // «Цены по договору» on, «Договор 12» (d12), 40 positions from Excel (two of them also «от 10»), one unknown article.
    $this->actingAs($admin);
    Livewire::test(ManageB2bSettings::class)->fillForm(['contract_prices_enabled' => true])->call('save')->assertHasNoFormErrors();
    Livewire::test(CreatePriceList::class)->fillForm(['name' => 'Договор 12', 'code' => 'd12'])->call('create')->assertHasNoFormErrors();
    $list = PriceList::query()->sole();
    $rows = [['Артикул', 'Цена', 'От количества']];

    foreach ($listed as $i => $product) {
        $rows[] = [$product->sku, match ($i) {
            0 => '900', 1 => '850', default => '700'
        }, 1];
    }

    $rows[] = [$tierOne->sku, '600', 10];
    $rows[] = [$tierTwo->sku, '650', 10];
    $rows[] = ['NOPE-1', '1', 1];
    Storage::disk('local')->put('price-lists/d12.xlsx', (string) file_get_contents(ImportFiles::xlsx(['Прайс' => $rows])));
    app(PriceListImporter::class)->start($admin, $list, 'price-lists/d12.xlsx', 'upsert');

    expect(PriceListItem::query()->where('price_list_id', $list->id)->count())->toBe(42)
        ->and($admin->notifications()->latest()->first()?->data['body'])->toContain('NOPE-1');

    Livewire::test(ViewCustomer::class, ['record' => $anna->uuid])->callAction('assign_price_list', ['price_list_id' => $list->id])->assertSee('Договор 12');
    // Companies are off: the price list is assigned to the buyer only, a company gets none (CP-08).
    $company = CustomerCompany::factory()->create(['customer_id' => $anna->id]);
    expect($anna->refresh()->price_list_id)->toBe($list->id)->and($company->refresh()->price_list_id)->toBeNull();

    // Anna: 40 contract positions, the others by the group; the label on the pages.
    foreach ($listed as $product) {
        expect($asAnna($product)[1])->toBe(PriceSource::Contract);
    }

    expect($asAnna($unlisted))->toBe([90_000, PriceSource::GroupDiscount]);
    signInCustomer($this, $anna);
    nextRequest();
    $viewer->beginRequest();
    $this->get('/product/poziciya-6')->assertOk()->assertSee('Цена по договору')->assertSee('700');
    $this->get('/product/svobodnaya')->assertOk()->assertDontSee('Цена по договору')->assertSee('900');

    // «fixed»: 900 of the contract wins over 850 of the group; «best»: 850 of the group, a tie is the contract.
    expect($asAnna($fixed))->toBe([90_000, PriceSource::Contract]);
    contractsOn(ContractPriceMode::Best);
    expect($asAnna($fixed))->toBe([85_000, PriceSource::GroupPrice])
        ->and($asAnna($equal))->toBe([85_000, PriceSource::Contract]);
    nextRequest();
    $viewer->beginRequest();
    $this->post('/cart/add', ['product_id' => $fixed->id, 'qty' => 1])->assertRedirect();
    $this->get('/cart')->assertOk()->assertSee('850')->assertDontSee('Цена по договору');
    CartItem::query()->delete();
    contractsOn();

    // A guest and the product feed see the retail price only.
    Auth::guard('customer')->logout();
    $this->flushSession();
    $viewer->beginRequest();
    $this->get('/product/poziciya-6')->assertOk()->assertSee(Money::format(100_000))->assertDontSee('Цена по договору');
    feedSettings();
    $offers = feedOffers(builtFeed());
    expect((string) $offers[$listed[5]->id]->price)->toBe('1000.00');

    // 10 pieces take the tier of the list; a variant with rows of its own does not take those of its card.
    expect($asAnna($tierOne, 10))->toBe([60_000, PriceSource::Contract])
        ->and($asAnna($tierOne, 9))->toBe([70_000, PriceSource::Contract]);
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard(['name' => 'Футболка', 'sku' => 'SHIRT', 'slug' => 'futbolka', 'category_id' => $category->id], $size);
    [$small, $medium] = array_map(fn (int $i): ProductVariant => variantOf($card, [$size->values[$i]], ['sku' => 'SHIRT-'.$i, 'base_price' => '1000.00', 'stock_qty' => 100]), [0, 1]);
    $this->actingAs($admin);
    $rowsService = app(PriceListService::class);
    $rowsService->setRow($admin, $list, $card->id, null, 1, '500');
    $rowsService->setRow($admin, $list, $card->id, null, 10, '400');
    $rowsService->setRow($admin, $list, $card->id, $small->id, 1, '600');
    expect($asAnna($small, 10))->toBe([60_000, PriceSource::Contract])
        ->and($asAnna($medium, 10))->toBe([40_000, PriceSource::Contract]);

    // A promo code and «Купите вместе» that do not work on discounted positions leave the contract positions alone.
    Auth::guard('web')->logout();
    discountsOn();
    togetherOn();
    $code = PromoCode::factory()->create(['code' => 'TEN', 'type' => PromoType::Percent, 'value' => '10.00', 'applies_to_discounted' => false, 'stackable_with_promotions' => true]);
    $code->groups()->sync([$opt->id]);
    $rule = togetherRule($unlisted, [$together], ['applies_to_discounted' => false]);
    $rule->groups()->sync([$opt->id]);
    app(DiscountRuleRepository::class)->bump();
    promoSignIn($this, $anna);
    $viewer->beginRequest();
    $cart = promoCart($unlisted, 1, 'TEN');
    CartItem::factory()->forProduct($together)->create(['cart_id' => $cart->id]);
    $pricing = app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart));
    expect($pricing->promo?->discount)->toBe(9_000)->and($pricing->discounts->total())->toBe(0);

    // Anna's order keeps «По договору: Договор 12».
    $cart = promoCart($listed[5], 2);
    app(CartService::class)->acknowledgePrices($cart);
    $order = promoCheckout($cart);
    $line = $order->items()->sole();
    expect($line->price)->toBe('700.00')->and($line->price_source)->toBe(PriceSource::Contract)
        ->and($line->priceSourceName())->toBe('По договору: Договор 12');

    // PUT /api/v1/prices with price_list d12 changes the row.
    Auth::guard('customer')->logout();
    $this->flushSession();
    apiOn();
    [$apiToken, $token] = apiToken([ApiAbility::PricesWrite]);
    $apiToken->forceFill(['created_by_user_id' => $admin->id])->save();
    apiCall($this, 'PUT', 'prices', $token, ['items' => [['sku' => $listed[5]->sku, 'price' => '690', 'price_list' => 'd12']]])
        ->assertOk()->assertJsonPath('items.0.result', 'ok');
    expect(PriceListItem::query()->where('price_list_id', $list->id)->where('product_id', $listed[5]->id)->value('price'))->toBe('690.00')
        ->and($asAnna($listed[5]))->toBe([69_000, PriceSource::Contract]);

    // The list ends at midnight: ordinary prices from that day, the cart says «Цены изменились».
    $this->actingAs($admin);
    Livewire::test(EditPriceList::class, ['record' => $list->getRouteKey()])->fillForm(['valid_until' => '2027-03-01'])->call('save')->assertHasNoFormErrors();
    signInCustomer($this, $anna);
    nextRequest();
    $viewer->beginRequest();
    CartItem::query()->delete();
    $this->post('/cart/add', ['product_id' => $listed[5]->id, 'qty' => 1])->assertRedirect();
    $this->get('/cart')->assertOk()->assertSee('690')->assertSee('Цена по договору')->assertDontSee('Цены изменились');
    $this->travelTo('2027-03-02 00:00:05');
    nextRequest();
    $viewer->beginRequest();
    $this->get('/cart')->assertOk()->assertSee('900')->assertDontSee('Цена по договору')->assertSee('Цены изменились');
    expect($asAnna($listed[5]))->toBe([90_000, PriceSource::GroupDiscount]);

    // The deleted list: the order keeps its name, the link is null.
    $this->actingAs($admin);
    Livewire::test(ListPriceLists::class)->callTableAction('delete', $list);
    expect($line->refresh()->price_list_id)->toBeNull()->and($line->priceSourceName())->toBe('По договору: Договор 12')
        ->and($anna->refresh()->price_list_id)->toBeNull();

    // «Быстрый заказ» on. Anna gets a new list, so that the preview is checked with contract prices too.
    Livewire::test(ManageB2bSettings::class)->fillForm(['quick_order_enabled' => true])->call('save')->assertHasNoFormErrors();
    contractList([[$listed[0], 1, '650.00'], [$listed[1], 1, '660.00']], $anna);
    $hidden = Category::factory()->create();
    $closed = sellable(['sku' => 'SECRET', 'category_id' => $hidden->id]);
    $opt->fill(['category_access_mode' => CategoryAccessMode::AllExcept])->save();
    $opt->categories()->sync([$hidden->id]);
    CatalogVersion::bump();
    CartItem::query()->delete();
    Auth::guard('web')->logout();
    // The component tests have no session before their first request (see tests/Support/quick_order.php).
    $this->actingAs($anna->refresh(), 'customer');
    app()->rebinding('request', fn ($app, $request) => $request->setLaravelSession($app['session.store']));
    request()->setLaravelSession(app('session.store'));
    $viewer->beginRequest();

    // 25 lines: 22 ready, one brought to 999 with a note, one «Не найден», one «Выберите модификацию».
    $lines = array_map(fn (Product $p): string => $p->sku.' 2', array_slice($listed, 0, 22));
    $lines[] = $listed[22]->sku.' 1500';
    $lines[] = $closed->sku.' 1';
    $lines[] = $card->sku.' 1';
    $component = quickParsed(implode("\n", $lines));
    $preview = quickPreview(implode("\n", $lines));
    [$clamped, $notFound, $choose] = array_slice($preview->lines, 22);
    expect($preview->lines)->toHaveCount(25)
        ->and($preview->of(QuickOrderLineStatus::Ready))->toHaveCount(23)
        ->and($clamped->qty)->toBe(999)->and($clamped->notes)->toBe(['Количество изменено до 999'])
        ->and($notFound->status)->toBe(QuickOrderLineStatus::NotFound)
        ->and($notFound->notes)->toBe(quickPreview('NO-SUCH-1 1')->lines[0]->notes)
        ->and($choose->notes)->toBe(['Выберите модификацию на странице товара']);
    $previewPrices = [];

    foreach ($preview->of(QuickOrderLineStatus::Ready) as $ready) {
        $previewPrices[$ready->product->id] = $ready->price;
    }

    expect($previewPrices[$listed[0]->id])->toBe(65_000)->and($previewPrices[$listed[2]->id])->toBe(90_000);
    quickAdd($component);
    $cartPrices = [];

    foreach (app(CartService::class)->summary(app(CartService::class)->current(request()))->lines as $cartLine) {
        $cartPrices[$cartLine->item->product_id] = $cartLine->currentPrice;
    }

    ksort($cartPrices);
    ksort($previewPrices);
    expect($cartPrices)->toBe($previewPrices);

    // «в наличии / нет»: a shortage says «Доступно меньше» without a number.
    sales(['stock_display' => StockDisplay::Presence]);
    $short = sellable(['sku' => 'FEW', 'stock_qty' => 3, 'category_id' => $category->id]);
    $line59 = quickPreview($short->sku.' 10')->lines[0];
    expect($line59->status)->toBe(QuickOrderLineStatus::Attention)->and($line59->notes)->toBe(['Доступно меньше']);
    sales(['stock_display' => StockDisplay::Exact]);

    // A file of 400 lines is read in two steps with the progress shown; 260 are found; the cart has 10 rows already.
    CartItem::query()->delete();
    $cart = app(CartService::class)->getOrCreate(request());
    $bulk = Category::factory()->create();
    $goods = Product::factory()->count(270)->inCategory($bulk)->create(['stock_qty' => 100, 'base_price' => '10.00']);

    foreach ($goods->take(10) as $product) {
        CartItem::factory()->forProduct($product)->create(['cart_id' => $cart->id]);
    }

    $file = "Артикул;Количество\n".$goods->skip(10)->map(fn (Product $p): string => $p->sku.';1')->implode("\n")
        ."\n".implode("\n", array_map(fn (int $i): string => "NONE-{$i};1", range(1, 140)));
    Queue::fake([ProcessQuickOrderFile::class]);
    signInCustomer($this, $anna);
    $this->post('/quick-order/file', ['file' => UploadedFile::fake()->createWithContent('zayavka.csv', $file)])->assertRedirect('/quick-order');
    $upload = QuickOrderUpload::query()->sole();
    $component = Livewire::test(QuickOrder::class)->assertSee('data-quick-order-progress', false);
    $done = [];

    while (app(QuickOrderUploads::class)->process($upload->id)) {
        $done[] = $upload->refresh()->rows_done;
    }

    $done[] = $upload->refresh()->rows_done;
    expect($done)->toBe([200, 400])->and($upload->status)->toBe(QuickOrderUploadStatus::Done);
    $component->call('checkUpload')->assertSet('uploadId', null);
    expect($component->get('rows'))->toHaveCount(400);
    $component->call('add')->assertSet('toAdd', 190);
    $component->call('addStep')->assertSet('added', 50);
    $component->call('addStep')->call('addStep')->call('addStep')->assertSet('added', 190)->assertSet('adding', false);

    expect(CartItem::query()->count())->toBe(200);
    $left = app(QuickOrderResolver::class)->resolve($component->get('rows'), request());
    expect($left->of(QuickOrderLineStatus::Attention))->toHaveCount(70)
        ->and($left->of(QuickOrderLineStatus::NotFound))->toHaveCount(140)
        ->and($left->of(QuickOrderLineStatus::Attention)[0]->notes[0])->toContain('В корзине уже 200 позиций');

    // The cart of 200 rows is checked out within the time of a web request (timed; the MySQL run is the real measure).
    resetFormGuard();
    // The 10 earlier rows were priced before: the buyer sees the new prices first (CA-12).
    app(CartService::class)->acknowledgePrices(app(CartService::class)->current(request()));
    $form = fillCheckout(Livewire::test(CheckoutForm::class));
    $this->travel(5)->seconds();
    $started = microtime(true);
    $form->call('submit')->assertHasNoErrors();
    $seconds = microtime(true) - $started;
    expect(Order::query()->latest('id')->firstOrFail()->items()->count())->toBe(200)->and($seconds)->toBeLessThan(20.0);

    // An archive bomb is refused.
    $bomb = (string) tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($bomb, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<a/>');
    $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('0', 5_000_000));
    $zip->close();
    signInCustomer($this, $anna);
    $this->post('/quick-order/file', ['file' => new UploadedFile($bomb, 'a.xlsx', null, null, true)])->assertSessionHasErrors('file');
    expect(QuickOrderUpload::query()->count())->toBe(1);

    // «Скачать не найденное» with =cmd opens without a formula.
    $download = quickParsed('=cmd 1')->call('downloadNotFound')->effects['download'];
    $path = (string) tempnam(sys_get_temp_dir(), 'nf');
    file_put_contents($path, base64_decode($download['content']));
    $reader = new Reader;
    $reader->open($path);
    $cells = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $sheetRow) {
            $cells[] = (string) $sheetRow->getCells()[0]->getValue();
        }
    }

    $reader->close();
    expect($cells)->toBe(['Артикул', "'=cmd"]);
});

/**
 * Acceptance scenario 60 (TZ 14): companies: a second company, a buyer, the roles, the manager leaves.
 */
it('runs scenario 60: a second company, a buyer, the roles and the manager who leaves', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    Http::preventStrayRequests();
    Mail::fake();
    Cache::flush();
    $this->withoutVite();
    resetFormGuard();
    sales(['min_order_amount' => 0, 'stock_tracking' => false]);
    $admin = User::factory()->admin()->create();

    // The catalog: 40 positions of the contract and Anna of «Опт» (10 % off), Boris of «Розница».
    $opt = CustomerGroup::factory()->discount(10)->create(['name' => 'Опт']);
    $category = Category::factory()->create(['slug' => 'kompanii']);
    /** @var list<Product> $listed */
    $listed = array_map(fn (int $i): Product => Product::factory()->inCategory($category)->create([
        'sku' => sprintf('K-%02d', $i), 'name' => "Позиция {$i}", 'slug' => "kompaniya-{$i}", 'base_price' => '1000.00', 'stock_qty' => 5000,
    ]), range(1, 40));
    $lamp = $listed[0];
    $anna = makeCustomer(['name' => 'Анна', 'email' => 'anna@example.test', 'phone' => '+79990000101', 'customer_group_id' => $opt->id]);
    $boris = makeCustomer(['name' => 'Борис', 'email' => 'boris@example.test', 'phone' => '+79990000102']);
    $retail = $boris->customer_group_id;

    // NF-173: the «skeletons» of the pages of a customer who takes no part in companies; they must be the same after the
    // function was on and is off again.
    $olga = makeCustomer(['name' => 'Ольга', 'email' => 'olga@example.test', 'phone' => '+79990000104']);
    $skeletons = function () use ($olga, $lamp): array {
        Cart::query()->where('customer_id', $olga->id)->delete();
        nextRequest();
        signInCustomer($this, $olga->refresh());
        resetFormGuard();
        $this->post('/cart/add', ['product_id' => $lamp->id, 'qty' => 1])->assertRedirect();
        $outlines = [];

        foreach (['/account', '/account/company', '/checkout', '/cart', '/product/kompaniya-1'] as $url) {
            nextRequest();
            signInCustomer($this, $olga);
            $outlines[$url] = outlineOf((string) $this->get($url)->assertOk()->getContent(), 'body');
        }

        Cart::query()->where('customer_id', $olga->id)->delete();
        nextRequest();

        return $outlines;
    };
    $before = $skeletons();

    // Companies off: the company page and the checkout know nothing of them, a customer without members costs no query.
    signInCustomer($this, $anna);
    $this->post('/account/company', ['name' => 'ООО «Ромашка»', 'inn' => '7700000009', 'kpp' => '770001001', 'ogrn' => '', 'legal_address' => 'Москва, ул. Садовая, 1'])->assertSessionDoesntHaveErrors();
    $romashka = CustomerCompany::query()->sole();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    nextRequest();
    signInCustomer($this, $boris);
    $this->post('/cart/add', ['product_id' => $lamp->id, 'qty' => 1])->assertRedirect();

    foreach (['/account/company', '/checkout', '/cart', '/product/kompaniya-1'] as $url) {
        nextRequest();
        signInCustomer($this, $boris);
        $this->get($url)->assertOk()->assertDontSee('data-buying-as', false)->assertDontSee('Добавить компанию');
    }

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'company_members'))->all())->toBe([])
        ->and($boris->refresh()->in_companies)->toBeFalse();
    Cart::query()->delete();

    // The administrator switches «Компании» on; Anna adds the second company, an IP.
    $this->actingAs($admin);
    Livewire::test(ManageB2bSettings::class)->fillForm(['companies_enabled' => true])->call('save')->assertHasNoFormErrors();
    expect(app(B2bSettings::class)->companies_enabled)->toBeTrue()->and(app(B2bSettings::class)->companies_seen)->toBeTrue();

    nextRequest();
    signInCustomer($this, $anna->refresh());
    $this->post('/account/companies', ['name' => 'ИП best-shop.example', 'inn' => '770000000082', 'kpp' => '', 'ogrn' => '', 'legal_address' => 'Москва, ул. Лесная, 2'])->assertSessionDoesntHaveErrors();
    $personalFirm = CustomerCompany::query()->where('inn', '770000000082')->sole();
    expect($anna->refresh()->in_companies)->toBeTrue()->and($anna->active_company_id)->toBe($romashka->id);

    $invite = function (Customer $who, CustomerCompany $company, string $email, string $role = 'buyer') {
        nextRequest();
        signInCustomer($this, $who->refresh());

        return $this->post(route('customer.companies.invite', $company->id), ['email' => $email, 'role' => $role]);
    };

    // An unconfirmed address sends nothing.
    $grigory = makeCustomer(['name' => 'Григорий', 'email' => 'grigory@example.test', 'email_verified_at' => null]);
    $other = companyOf($grigory, ['name' => 'ООО «Василёк»', 'inn' => '7707083893']);
    refreshCompany($other);
    $invite($grigory, $other, 'nobody@example.test')->assertRedirect();
    expect(fn () => app(CompanyInvitationService::class)->invite($grigory->refresh(), $other->id, 'nobody@example.test', CompanyRole::Buyer))->toThrow(CompanyException::class);
    Mail::assertNothingSent();

    $invite($anna, $romashka, 'BORIS@example.test')->assertSessionDoesntHaveErrors();
    preg_match('#company-invitations/([A-Za-z0-9]+)#', Mail::sent(CompanyInvitationMail::class)->sole()->acceptUrl, $found);
    $token = $found[1];

    // The name of the second company does not become a link in the letter.
    $invite($anna, $personalFirm, 'vera@example.test')->assertSessionDoesntHaveErrors();
    preg_match('#company-invitations/([A-Za-z0-9]+)#', Mail::sent(CompanyInvitationMail::class)->last()->acceptUrl, $found);
    $veraToken = $found[1];
    expect(Mail::sent(CompanyInvitationMail::class)->last()->render())->not->toContain('best-shop.example')->toContain("best-shop\u{2060}.\u{2060}example");

    foreach (range(3, 10) as $i) {
        $invite($anna, $romashka, "guest{$i}@example.test")->assertSessionDoesntHaveErrors();
    }

    $invite($anna, $romashka, 'guest11@example.test')->assertSessionHasErrors('email');
    Mail::assertSent(CompanyInvitationMail::class, 10);

    // Another address, even one that differs only by an accent, cannot accept; Boris with the confirmed one can.
    $url = route('customer.company.invitation', $token);

    // The accent collation of MySQL takes «véra» for «vera» (D-392), so Vera herself has no account here.
    foreach ([[$url, $romashka, 'viktor@example.test'], [route('customer.company.invitation', $veraToken), $personalFirm, 'véra@example.test']] as [$link, $company, $email]) {
        $stranger = makeCustomer(['email' => $email]);
        nextRequest();
        signInCustomer($this, $stranger);
        $this->post($link)->assertSessionHasErrors('invitation');
        expect(memberOf($company, $stranger))->toBeNull();
        $stranger->delete();
    }

    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->post($url)->assertSessionDoesntHaveErrors();
    $borisRow = memberOf($romashka, $boris);
    expect($borisRow->role)->toBe(CompanyRole::Buyer)->and($borisRow->status)->toBe(CompanyMemberStatus::Active);

    nextRequest();
    signInCustomer($this, $anna->refresh());
    $this->post(route('customer.companies.member', [$romashka->id, $borisRow->id]), ['role' => 'buyer', 'order_limit' => '100 000'])->assertSessionDoesntHaveErrors();
    expect($borisRow->refresh()->order_limit)->toBe('100000.00');

    // «Договор 12» is assigned to the company; Boris buys for it with Anna's group and the contract prices.
    contractsOn();
    $list = contractList(array_map(fn (Product $product, int $i): array => [$product, 1, $i === 0 ? '800.00' : '700.00'], $listed, array_keys($listed)), null, ['name' => 'Договор 12']);
    $this->actingAs($admin);
    Livewire::test(ViewCompany::class, ['record' => $romashka->id])->callAction('assign_price_list', ['price_list_id' => $list->id])->assertHasNoActionErrors();
    expect($romashka->refresh()->price_list_id)->toBe($list->id);

    $buyAs = function (Customer $who, ?int $companyId): void {
        nextRequest();
        signInCustomer($this, $who->refresh());
        $this->post(route('customer.buying-as'), ['company' => $companyId])->assertSessionDoesntHaveErrors();
    };
    $priced = function (Customer $who) use ($listed): array {
        actingCustomer($who);

        return array_map(function (Product $product): array {
            $price = app(PriceResolver::class)->resolve($product, app(ViewerContext::class)->group(), 1);

            return [$price->unitPrice, $price->source];
        }, $listed);
    };

    $buyAs($boris, $romashka->id);
    expect(array_column($priced($boris), 1))->toBe(array_fill(0, 40, PriceSource::Contract))
        ->and(app(ViewerContext::class)->group()->id)->toBe($opt->id);
    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->get('/product/kompaniya-2')->assertOk()->assertSee('Цена по договору')->assertSee('700');

    $buyAs($boris, null);
    expect(array_unique(array_column($priced($boris), 0)))->toBe([100_000]);
    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->get('/product/kompaniya-2')->assertOk()->assertDontSee('Цена по договору');

    // 120 000 ₽ is above the limit, 80 000 ₽ is placed; the order carries the company and its requisites.
    $buyAs($boris, $romashka->id);
    $orderFor = function (Customer $who, int $qty) use ($lamp): Order {
        Cart::query()->where('customer_id', $who->id)->delete();
        $order = placeForCustomer($who, $lamp, $qty);
        Cart::query()->where('customer_id', $who->id)->delete();

        return $order;
    };
    expect(fn () => $orderFor($boris, 150))->toThrow(SalesException::class, 'предела')
        ->and(Order::query()->count())->toBe(0);
    $borisOrder = $orderFor($boris, 100);
    expect($borisOrder->total)->toBe('80000.00')->and($borisOrder->customer_company_id)->toBe($romashka->id)
        ->and($borisOrder->customer_id)->toBe($boris->id)->and($borisOrder->payer_snapshot['company']['inn'])->toBe('7700000009');

    // Anna's own order, her order for the company and the order of one more buyer.
    $buyAs($anna, null);
    $annaPersonal = $orderFor($anna, 1);
    $buyAs($anna, $romashka->id);
    $annaCompany = $orderFor($anna, 1);
    $viktor = makeCustomer(['name' => 'Виктор', 'email' => 'viktor@example.test', 'phone' => '+79990000103']);
    addMember($romashka, $viktor);
    $buyAs($viktor, $romashka->id);
    $viktorOrder = $orderFor($viktor, 1);

    $sees = function (Customer $who, array $visible, array $hidden): void {
        nextRequest();
        signInCustomer($this, $who->refresh());
        $page = $this->get('/account/orders')->assertOk();

        foreach ($visible as $order) {
            $page->assertSee($order->number);
            nextRequest();
            $this->get('/account/orders/'.$order->uuid)->assertOk();
        }

        foreach ($hidden as $order) {
            $page->assertDontSee($order->number);
            nextRequest();
            $this->get('/account/orders/'.$order->uuid)->assertNotFound();
        }
    };

    $sees($anna, [$borisOrder, $annaCompany, $annaPersonal, $viktorOrder], []);
    $this->get('/account/orders/'.$borisOrder->uuid)->assertOk()->assertSee('Борис')->assertDontSee('+79990000102')->assertDontSee('boris@example.test');
    $sees($boris, [$borisOrder], [$annaPersonal, $annaCompany, $viktorOrder]);

    nextRequest();
    signInCustomer($this, $anna->refresh());
    $this->post(route('customer.companies.member', [$romashka->id, $borisRow->id]), ['role' => 'buyer', 'order_limit' => '100000', 'sees_all_orders' => '1'])->assertSessionDoesntHaveErrors();
    $sees($boris, [$borisOrder, $annaCompany, $viktorOrder], [$annaPersonal]);

    // Anna makes Boris the second manager and deletes her account: the company stays, Boris is the main one.
    nextRequest();
    signInCustomer($this, $anna->refresh());
    $this->post(route('customer.companies.member', [$romashka->id, $borisRow->id]), ['role' => 'owner'])->assertSessionDoesntHaveErrors();
    nextRequest();
    signInCustomer($this, $anna->refresh());
    $this->post('/account/security/delete');
    $this->post('/account/security/delete/confirm', ['code' => lastSentCode(VerificationPurpose::DeleteAccount)])->assertSessionDoesntHaveErrors();
    expect($anna->refresh()->deletion_requested_at)->not->toBeNull();
    $this->travel(31)->days();
    $this->artisan('shop:anonymize-customers')->assertSuccessful();

    $access = app(CompanyAccess::class);
    $access->flush();
    expect($anna->refresh()->anonymized_at)->not->toBeNull()
        ->and($romashka->refresh()->customer_id)->toBe($boris->id)
        ->and($romashka->archived_at)->toBeNull()
        ->and(memberOf($romashka, $anna))->toBeNull()
        // Her single company without orders and members goes with her.
        ->and(CustomerCompany::query()->whereKey($personalFirm->id)->exists())->toBeFalse()
        ->and(CompanyMember::query()->where('status', CompanyMemberStatus::Invited->value)->where('invited_by_customer_id', $anna->id)->count())->toBe(0)
        ->and(Order::query()->where('customer_company_id', $romashka->id)->count())->toBe(3);

    // The group of the company is now Boris's, or the one staff pinned.
    nextRequest();
    $membership = $access->membership($boris->refresh(), $romashka->id);
    expect($access->groupIdFor($boris, $membership))->toBe($retail);
    $dealer = CustomerGroup::factory()->create(['name' => 'Дилер']);
    $this->actingAs($admin);
    Livewire::test(ViewCompany::class, ['record' => $romashka->id])->callAction('group', ['group_id' => $dealer->id]);
    $access->flush();
    expect($access->groupIdFor($boris, $access->membership($boris, $romashka->id)))->toBe($dealer->id);
    Livewire::test(ViewCompany::class, ['record' => $romashka->id])->callAction('group', ['group_id' => null]);

    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->get('/account/orders/'.$annaCompany->uuid)->assertOk()->assertSee('Удалённый покупатель');

    // Two managers of another company cannot both step down (at once: the MySQL test below); the only manager of a
    // company with orders who is anonymized archives it.
    $grigory->forceFill(['email_verified_at' => now()])->save();
    $second = makeCustomer();
    addMember($other, $second, CompanyRole::Owner);
    $members = app(CompanyMemberService::class);
    $members->update($grigory->refresh(), $other->id, memberOf($other, $grigory)->id, ['role' => CompanyRole::Buyer]);
    expect(fn () => $members->update($second->refresh(), $other->id, memberOf($other, $second)->id, ['role' => CompanyRole::Buyer]))->toThrow(CompanyException::class);
    $grigoryOrder = Order::factory()->create();
    $grigoryOrder->forceFill(['customer_id' => $grigory->id, 'customer_company_id' => $other->id])->save();
    refreshCompany($other);
    app(CustomerAnonymizer::class)->anonymize($second->refresh());
    expect($other->refresh()->archived_at)->not->toBeNull()->and($other->inn)->toBe('')->and($other->name)->toBe('Удалённая компания')
        ->and($other->customer_id)->toBeNull()->and(CompanyMember::query()->where('customer_company_id', $other->id)->count())->toBe(0);

    // Boris removes Viktor: the next request is «as myself», the cart is recalculated, the orders are closed to him.
    $buyAs($viktor, $romashka->id);
    $cart = companyCart($viktor->refresh(), $listed[1], 1);
    expect(app(CartService::class)->summary($cart)->itemsTotal)->toBe(70_000);
    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->post(route('customer.companies.remove', [$romashka->id, memberOf($romashka, $viktor)->id]))->assertSessionDoesntHaveErrors();

    nextRequest();
    actingCustomer($viktor);
    $summary = app(CartService::class)->summary($cart->refresh());
    expect($access->acting($viktor))->toBeNull()->and($viktor->refresh()->active_company_id)->toBeNull()
        ->and($summary->itemsTotal)->toBe(100_000)->and($summary->hasChanges)->toBeTrue();
    // His own orders for the company are no longer his to open: they stay with the company.
    $sees($viktor, [], [$viktorOrder, $borisOrder]);
    expect($viktorOrder->refresh()->customer_company_id)->toBe($romashka->id);

    // Companies off: Boris, the manager, sees one company of his own and its price list does not apply.
    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->post('/account/companies', ['name' => 'ИП Борисов', 'inn' => '770000000082', 'kpp' => '', 'ogrn' => '', 'legal_address' => 'Тула'])->assertSessionDoesntHaveErrors();
    $borisFirm = CustomerCompany::query()->where('name', 'ИП Борисов')->sole();
    $this->actingAs($admin);
    Livewire::test(ManageB2bSettings::class)->fillForm(['companies_enabled' => false])->call('save')->assertHasNoFormErrors();
    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->get('/account/company')->assertOk()->assertSee('Ромашка')->assertDontSee('ИП Борисов')->assertDontSee('Добавить компанию')->assertDontSee('data-buying-as', false);
    $this->get('/account/companies/'.$borisFirm->id)->assertNotFound();
    expect(array_unique(array_column($priced($boris->refresh()), 0)))->toBe([100_000])
        ->and(CompanyMember::query()->where('customer_company_id', $romashka->id)->count())->toBeGreaterThan(0)
        ->and($borisFirm->refresh()->archived_at)->toBeNull();

    foreach ($skeletons() as $url => $outline) {
        expect($outline)->toBe($before[$url], $url);
    }

    // On again: everything returns.
    $this->actingAs($admin);
    Livewire::test(ManageB2bSettings::class)->fillForm(['companies_enabled' => true])->call('save')->assertHasNoFormErrors();
    nextRequest();
    signInCustomer($this, $boris->refresh());
    $this->get('/account/company')->assertOk()->assertSee('Ромашка')->assertSee('ИП Борисов');
    $this->get('/account/companies/'.$borisFirm->id)->assertOk();
    $buyAs($boris, $romashka->id);
    expect(array_column($priced($boris), 1))->toBe(array_fill(0, 40, PriceSource::Contract));
});

it('scenario 60, MySQL: two managers stepping down at once leave one manager', function (): void {
    companiesOn();
    $first = makeCustomer();
    $second = makeCustomer();
    $company = companyOf($first);
    $other = addMember($company, $second, CompanyRole::Owner);
    $mine = memberOf($company, $first);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(CompanyMemberService::class)->update($first, $company->id, $mine->id, ['role' => CompanyRole::Buyer]);
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'company-demote', (string) $company->id, (string) $other->id, (string) $second->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();
    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('REFUSED')
        ->and(CompanyMember::query()->where('customer_company_id', $company->id)->where('role', CompanyRole::Owner->value)->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('scenario 58, MySQL: two orders at once get different managers', function (): void {
    automationOn();
    desk(['manager_field_enabled' => true]);
    [$first, $second] = User::factory()->count(2)->create()->all();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$first->id, $second->id]]]);
    [$one, $two] = Order::factory()->order()->count(2)->create()->all();

    DB::commit();
    $this->committedFixtures = true;

    assertRoundRobinUnderLock($rule, $one, $two, $first, $second);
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

/**
 * Acceptance scenario 61 (TZ 14): deferred payment — the limit, the order, the payments and the overdue. The two orders
 * of 60 000 ₽ at once are the MySQL test of tests/Feature/B2b/Credit/ParallelMysqlTest.php.
 */
it('runs scenario 61: deferred payment from the limit to the overdue', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    Http::preventStrayRequests();
    $this->withoutVite();
    resetFormGuard();
    sales(['min_order_amount' => 0]);
    notif();
    returnsOn();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $pay = fn () => app(CheckoutMethods::class)->payments();
    $owner = makeCustomer(['name' => 'Руководитель Ромашки']);
    $buyer = makeCustomer(['email' => 'zakup@example.test', 'name' => 'Закупщик']);
    $methods = count($pay());

    // Off: the methods are as before, and without the payment marks the switch is refused.
    livewireWithCart(CheckoutForm::class, cartWith(sellable()))->assertDontSee('отсрочк');
    Livewire::test(ManageB2bSettings::class)->fillForm(['credit_enabled' => true])->call('save')->assertHasFormErrors(['credit_enabled']);

    // The marks and the deferred payment on; «ООО Ромашка» gets 150 000 ₽ for 14 days.
    payments();
    Livewire::test(ManageB2bSettings::class)->fillForm(['credit_enabled' => true])->call('save')->assertHasNoFormErrors();
    companiesOn();
    $company = companyOf($owner, ['name' => 'ООО «Ромашка»']);
    addMember($company, $buyer);
    Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])
        ->callAction('credit_terms', ['credit_limit' => '150000', 'term_days' => 14, 'is_active' => true])->assertHasNoActionErrors();
    $account = CreditAccounts::find($company);
    $buyer->forceFill(['active_company_id' => $company->id])->save();

    $unit = sellable(['sku' => 'CR-1', 'base_price' => '1000.00', 'stock_qty' => 1000]);
    $first = placeOnCredit($buyer->refresh(), $unit, 80);
    expect($first->credit_term_days)->toBe(14)->and($first->credit_account_id)->toBe($account->id)
        ->and(creditFigures($account)->available(15_000_000))->toBe(7_000_000);

    // 90 000 ₽ is not offered, the other methods stay.
    $page = livewireWithCart(CheckoutForm::class, companyCart($buyer->refresh(), sellable(['base_price' => '90000.00'])));
    $page->assertDontSee('Оплата с отсрочкой (14 дней)')->assertSee('Доступно по отсрочке: 70')->assertSee($pay()[0]->name);
    expect($pay())->toHaveCount($methods);

    // 100 000 ₽ of which 40 000 ₽ by a certificate: 60 000 ₽ fit into 70 000 ₽.
    actingCustomer($buyer->refresh());
    expect(app(CreditService::class)->offer($buyer->refresh(), 6_000_000)->option)->not->toBeNull()
        ->and(app(CreditService::class)->offer($buyer->refresh(), 10_000_000)->option)->toBeNull();

    // The first order: confirmed and completed, the due date runs from the completion.
    $this->actingAs($admin);
    app(OrderService::class)->changeStatus($first->refresh(), OrderStatus::Confirmed, $admin);
    app(OrderService::class)->changeStatus($first, OrderStatus::Ready, $admin);
    app(OrderService::class)->changeStatus($first, OrderStatus::Completed, $admin);
    expect($first->refresh()->payment_due_at->toDateString())->toBe('2027-03-15');
    app(CreditAccounts::class)->save($admin, $company, ['credit_limit' => '150000', 'term_days' => 30]);
    expect($first->refresh()->payment_due_at->toDateString())->toBe('2027-03-15')->and($first->credit_term_days)->toBe(14);

    // A return of 20 000 ₽ lowers the debt of the first order to 60 000 ₽; an overpayment of another does not.
    returned($first->refresh(), [20]);
    expect(PaymentSummary::of($first->refresh())->remaining())->toBe(6_000_000)->and(creditFigures($account)->debt)->toBe(6_000_000);
    $second = placeOnCredit($buyer->refresh(), sellable(['base_price' => '10000.00']));
    pay($second, 15000, overpay: true);
    expect(creditFigures($account)->debt)->toBe(6_000_000);

    // The accountant marks the payment: the limit is free; the marks cannot be switched off.
    pay($first, 20000);
    expect(creditFigures($account)->available(15_000_000))->toBe(11_000_000);
    $this->actingAs($admin);
    Livewire::test(ManageOrderDeskSettings::class)->fillForm(['payments_enabled' => false])->call('save')->assertHasFormErrors(['payments_enabled']);

    // The editor: into deferred payment above the limit only with the right, within it freely, and back.
    $personal = creditAccount($owner, '5000.00');
    $plain = editableOrder([[sellable(['base_price' => '6000.00']), 1]], attributes: ['customer_id' => $owner->id, 'payment_method' => 'Наличными при получении']);
    $manager = staffWith(['orders.view', 'orders.update', 'orders.edit_items']);
    expect(fn () => saveEdit($plain, editData($plain, ['paymentMethod' => CreditService::KEY]), $manager))->toThrow(SalesException::class);
    $personal->forceFill(['credit_limit' => '10000.00'])->save();
    saveEdit($plain, editData($plain, ['paymentMethod' => CreditService::KEY]), $manager);
    expect($plain->refresh()->credit_account_id)->toBe($personal->id)->and(creditFigures($personal)->debt)->toBe(600_000);
    saveEdit($plain, editData($plain, ['paymentMethod' => 'nalicnymi-pri-polucenii']), $manager);
    expect($plain->refresh()->credit_account_id)->toBeNull()->and(creditFigures($personal)->debt)->toBe(0);

    // Past the due date of an unpaid order: overdue, no new deferred payment, one reminder, a digest without names.
    creditOn(['credit_reminders' => true, 'credit_staff_digest' => true]);
    $this->travelTo('2027-03-16 05:20:00');
    expect(creditFigures($account)->overdue)->toBe(4_000_000);
    actingCustomer($buyer->refresh());
    expect(app(CreditService::class)->offer($buyer->refresh(), 100)->reason)->toContain('просроченная');
    Queue::fake();
    $this->artisan('shop:b2b')->assertSuccessful();
    $this->artisan('shop:b2b')->assertSuccessful();
    // The author and the manager of the company, once each.
    Queue::assertPushed(SendCreditReminder::class, 2);
    Queue::assertPushed(SendCreditDigest::class, fn (SendCreditDigest $job): bool => $job->params['count'] === '1'
        && preg_replace('/\s+/u', ' ', $job->params['amount']) === '40 000 ₽' && array_keys($job->params) === ['count', 'amount']);

    // «Задолженность» escapes what looks like a formula.
    $company->forceFill(['name' => '=HYPERLINK("x")'])->save();
    $path = (string) tempnam(sys_get_temp_dir(), 'debts');
    app(DebtsExport::class)->export(Debts::debtors(), $path);
    $reader = new Reader;
    $reader->open($path);
    $names = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $names[] = $row->toArray()[0];
        }
    }
    $reader->close();
    expect($names)->toContain('\'=HYPERLINK("x")');

    // Companies off: the company terms are not offered nor shown, the own terms of the buyer work.
    companiesOn(['companies_enabled' => false]);
    $this->actingAs($admin);
    Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])->assertActionHidden('credit_terms')->assertDontSee(__('b2b.credit.title'));
    $own = creditAccount($buyer, '1000.00');
    actingCustomer($buyer->refresh());
    expect(app(CreditService::class)->accountFor($buyer->refresh())?->id)->toBe($own->id);
});
