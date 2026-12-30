<?php

declare(strict_types=1);

use App\Settings\NotificationSettings;
use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Enums\OrderStatus;
use App\Enums\WebhookEvent;
use App\Jobs\CollectStockWebhooks;
use App\Jobs\DeliverWebhook;
use App\Jobs\RunAutomationRule;
use App\Jobs\SendOrderNotifications;
use App\Mail\AutomationNoticeMail;
use App\Models\AdminAuditEntry;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Automation\AutomationRuleIndex;
use App\Services\Automation\AutomationRules;
use App\Services\Automation\RuleRunner;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockService;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/telegram_staff.php';
require_once __DIR__.'/../../Support/payments.php';

beforeEach(function (): void {
    notif();
    automationOn();
    desk(['manager_field_enabled' => true]);
    Mail::fake();
});

function automationOrder(array $attributes = []): Order
{
    $order = app(OrderService::class)->createFromCart(cartWith(sellable(['base_price' => '60000.00'])), checkoutData());

    if ($attributes !== []) {
        $order->forceFill($attributes)->save();
    }

    return $order->refresh();
}

function runAutomation(int $ruleId, Order $order, string $key = 'created', string $trigger = 'order_created'): void
{
    app()->call([new RunAutomationRule($ruleId, $trigger, 'order', $order->id, $key), 'handle']);
}

it('sends the work chat a message without the phone, e-mail or address of the buyer (AR-04, NF-178)', function (): void {
    fakeTelegramSend();
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_telegram', 'to' => 'chat', 'text' => 'Проверить {number} на {total} <b>']], [], ['name' => 'Чат']);
    Queue::fake([SendOrderNotifications::class]);

    $order = automationOrder();
    $calls = telegramCalls()['sendMessage'] ?? [];

    expect($calls)->toHaveCount(1);
    $text = (string) json_encode($calls[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expect($text)->toContain('Правило «Чат»')->toContain($order->number)->toContain('Проверить '.$order->number)->toContain('&lt;b&gt;')
        ->not->toContain('900')->not->toContain('123-45-67')->not->toContain('ivan@example.com')->not->toContain('Тестов');
});

it('writes to a linked staff member, and skips one without a chat (AR-04)', function (): void {
    staffBot();
    fakeTelegramSend();
    Queue::fake([SendOrderNotifications::class]);
    [$linked] = linkedStaff();
    $other = User::factory()->withPermissions(['orders.view'])->create();
    $rule = automationRule(AutomationTrigger::OrderCreated, [
        ['type' => 'notify_telegram', 'to' => 'staff', 'user_id' => $linked->id],
        ['type' => 'notify_telegram', 'to' => 'staff', 'user_id' => $other->id],
    ]);

    automationOrder();

    expect(telegramCalls()['sendMessage'] ?? [])->toHaveCount(1)
        ->and(runOf($rule)->result)->toBe(AutomationRunResult::Partial)
        ->and(runOf($rule)->results[1]['code'])->toBe('recipient_not_found');
});

it('mails staff and the shop addresses, never another address (AR-04)', function (): void {
    $staff = User::factory()->create(['email' => 'boss@example.com']);
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'staff', 'user_ids' => [$staff->id]]]);
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']]);

    automationOrder();

    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $mail): bool => $mail->hasTo('boss@example.com'));
    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $mail): bool => $mail->hasTo('shop@example.com'));
    $mail = Mail::sent(AutomationNoticeMail::class)->first();
    expect($mail->render())->not->toContain('123-45-67')->not->toContain('ivan@example.com')->not->toContain('Тестов');
});

it('tags the request once and leaves a request with the tag as it is (AR-04)', function (): void {
    $tag = orderTag();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'add_tag', 'tag_id' => $tag->id]]);
    $order = automationOrder();

    AutomationRun::query()->delete();
    runAutomation($rule->id, $order);

    expect($order->tags()->pluck('name')->all())->toBe(['Крупный'])
        ->and((int) DB::table('order_tag')->value('automation_rule_id'))->toBe($rule->id)
        ->and(runOf($rule)->results[0]['code'])->toBe('already_tagged')
        ->and(runOf($rule)->result)->toBe(AutomationRunResult::Done);
});

it('skips an action whose tag, endpoint or function is gone and says so (AR-06)', function (): void {
    webhooksOn(['webhooks_enabled' => false]);
    $rule = automationRule(AutomationTrigger::OrderCreated, [
        ['type' => 'add_tag', 'tag_id' => 987654],
        ['type' => 'send_webhook', 'endpoint_id' => 987654],
        ['type' => 'notify_email', 'to' => 'shop'],
    ]);
    Queue::fake([RunAutomationRule::class]);
    $order = automationOrder();

    runAutomation($rule->id, $order);

    expect(array_column(runOf($rule)->results, 'code'))->toBe(['recipient_not_found', 'webhooks_off', 'queued'])
        ->and(runOf($rule)->result)->toBe(AutomationRunResult::Partial)
        ->and(app(AutomationRules::class)->warnings($rule->refresh()))->not->toBe([]);
});

it('assigns a manager in turns and skips a switched off one (AR-04)', function (): void {
    [$first, $second, $third] = [User::factory()->create(), User::factory()->create(['is_active' => false]), User::factory()->create()];
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$first->id, $second->id, $third->id], 'replace' => false]]);

    $managers = array_map(fn (): ?int => automationOrder()->manager_id, range(1, 3));

    expect($managers)->toBe([$first->id, $third->id, $first->id])
        ->and($rule->refresh()->round_robin_cursor)->toBe($first->id)
        ->and(AdminAuditEntry::query()->where('action', 'order.manager_changed')->count())->toBe(3);
});

it('keeps the assigned manager unless the rule replaces it (AR-04)', function (): void {
    [$old, $new] = [User::factory()->create(), User::factory()->create()];
    $keep = automationRule(AutomationTrigger::OrderStatusChanged, [['type' => 'assign_manager', 'mode' => 'user', 'user_id' => $new->id]], ['statuses' => ['confirmed']]);
    $order = automationOrder(['manager_id' => $old->id]);

    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, $old);

    expect($order->refresh()->manager_id)->toBe($old->id)->and(runOf($keep)->results[0]['code'])->toBe('already_set');

    $keep->update(['actions' => [['type' => 'assign_manager', 'mode' => 'user', 'user_id' => $new->id, 'replace' => true]]]);
    app(OrderService::class)->changeStatus($order, OrderStatus::Shipped, $old);
    $keep->update(['conditions' => ['statuses' => ['shipped']]]);
    AutomationRun::query()->delete();
    runAutomation($keep->id, $order->refresh(), '999', 'order_status_changed');

    expect($order->refresh()->manager_id)->toBe($new->id);
});

it('skips the assignment while the manager field is off, or nobody is left (AR-04)', function (): void {
    $gone = User::factory()->create(['is_active' => false]);
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'round_robin', 'user_ids' => [$gone->id]]]);
    $order = automationOrder();

    expect($order->manager_id)->toBeNull()->and(runOf($rule)->results[0]['code'])->toBe('recipient_not_found');

    desk(['manager_field_enabled' => false]);
    AutomationRun::query()->delete();
    runAutomation($rule->id, $order);

    expect(runOf($rule)->results[0]['code'])->toBe('manager_off');
});

it('does not run other rules for the change a rule makes (AR-06)', function (): void {
    $manager = User::factory()->create();
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'assign_manager', 'mode' => 'user', 'user_id' => $manager->id]]);
    $total = automationRule(AutomationTrigger::OrderTotalReached, [['type' => 'notify_email', 'to' => 'shop']], ['total_from' => '1.00']);
    $status = automationRule(AutomationTrigger::OrderStatusChanged, [['type' => 'notify_email', 'to' => 'shop']], ['statuses' => ['new']]);

    automationOrder();

    expect(AutomationRun::query()->where('automation_rule_id', $total->id)->count())->toBe(1)
        ->and(AutomationRun::query()->where('automation_rule_id', $status->id)->count())->toBe(0)
        ->and(AutomationRun::query()->count())->toBe(2);
});

it('sends automation.fired with the rule and the request or the unit (WH-03, AR-04)', function (): void {
    webhooksOn();
    $endpoint = webhookEndpoint([WebhookEvent::OrderCreated], ['events' => []]);
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3]);
    automationRule(AutomationTrigger::OrderCreated, [['type' => 'send_webhook', 'endpoint_id' => $endpoint->id]], [], ['name' => 'Учёт']);
    automationRule(AutomationTrigger::LowStock, [['type' => 'send_webhook', 'endpoint_id' => $endpoint->id]]);
    Queue::fake([DeliverWebhook::class]);

    $order = automationOrder();
    app(StockService::class)->setStock(sellable(['stock_qty' => 9, 'sku' => 'W-1']), 1);

    [$first, $second] = WebhookDelivery::query()->where('event', 'automation.fired')->orderBy('id')->get()->all();
    expect(json_decode((string) $first->payload, true)['data'])->toMatchArray(['rule' => 'Учёт', 'number' => $order->number])
        ->and($first->subject_id)->toBe($order->id)
        ->and($first->payload)->not->toContain('123-45-67')
        ->and(json_decode((string) $second->payload, true)['data']['item'])->toMatchArray(['sku' => 'W-1', 'available' => 1]);
});

it('continues from the first unfinished action after a retry (AR-05)', function (): void {
    $tag = orderTag();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop'], ['type' => 'add_tag', 'tag_id' => $tag->id]]);
    Queue::fake([RunAutomationRule::class]);
    $order = automationOrder();
    // The job died after the first action.
    AutomationRun::query()->create([
        'automation_rule_id' => $rule->id, 'event' => 'order_created', 'subject_type' => 'order', 'subject_id' => $order->id, 'event_key' => 'created',
        'results' => [['action' => 'notify_email', 'status' => 'done', 'code' => 'queued']], 'created_at' => now(),
    ]);

    runAutomation($rule->id, $order);
    runAutomation($rule->id, $order);

    Mail::assertNotSent(AutomationNoticeMail::class);
    expect($order->tags()->count())->toBe(1)
        ->and(runOf($rule)->result)->toBe(AutomationRunResult::Done)
        ->and($rule->refresh()->fired_count)->toBe(1);
});

it('goes on after a failed action and switches a rule off after 20 failed runs (AR-05, AR-06)', function (): void {
    $tag = orderTag();
    $broken = automationRule(AutomationTrigger::OrderCreated, [['type' => 'nonsense'], ['type' => 'add_tag', 'tag_id' => $tag->id]]);
    Queue::fake([RunAutomationRule::class]);
    $order = automationOrder();

    runAutomation($broken->id, $order);

    expect(runOf($broken)->result)->toBe(AutomationRunResult::Partial)
        ->and($order->tags()->count())->toBe(1)
        ->and($broken->refresh()->failures_in_row)->toBe(1);

    $broken->forceFill(['failures_in_row' => 19])->save();
    AutomationRun::query()->delete();
    runAutomation($broken->id, $order);

    expect($broken->refresh()->is_active)->toBeFalse()->and($broken->disabled_reason?->value)->toBe('failures');
});

it('pauses a rule that fires more than the limit within an hour, with one notice (AR-06)', function (): void {
    app(IntegrationSettings::class)->automation_hourly_cap = 2;
    app(IntegrationSettings::class)->save();
    $tag = orderTag();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'add_tag', 'tag_id' => $tag->id]]);

    $orders = array_map(fn (): Order => automationOrder(), range(1, 4));

    expect($rule->refresh()->paused_until)->not->toBeNull()
        ->and($rule->fired_count)->toBe(2)
        ->and($orders[2]->tags()->count())->toBe(0)
        ->and(runOf($rule, $orders[2]->id)->results)->toMatchArray(['reason' => 'paused']);
    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $mail): bool => str_contains($mail->heading, 'приостановлено'));
    expect(Mail::sent(AutomationNoticeMail::class))->toHaveCount(1);

    $this->travel(61)->minutes();
    AutomationRuleIndex::forget();

    expect(automationOrder()->tags()->count())->toBe(1);
});

it('sends at most 30 notices an hour per rule, then one «ещё N» (AR-06)', function (): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']]);
    Queue::fake([RunAutomationRule::class, SendOrderNotifications::class]);
    $orders = Order::factory()->count(33)->create(['total' => '10.00']);

    $orders->each(fn (Order $order) => runAutomation($rule->id, $order));

    expect(Mail::sent(AutomationNoticeMail::class))->toHaveCount(30)
        ->and(runOf($rule, $orders[32]->id)->results[0]['code'])->toBe('limited')
        ->and(runOf($rule, $orders[32]->id)->result)->toBe(AutomationRunResult::Done);

    $this->artisan('shop:integrations')->assertSuccessful();
    expect(Mail::sent(AutomationNoticeMail::class))->toHaveCount(30);

    $this->travel(61)->minutes();
    $this->artisan('shop:integrations')->assertSuccessful();
    $this->artisan('shop:integrations')->assertSuccessful();

    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $mail): bool => $mail->lines === [__('automation.notice.limited', ['count' => 3])]);
    expect(Mail::sent(AutomationNoticeMail::class))->toHaveCount(31);
});

it('does not fire twice for the external loop through a webhook and the API in a day (AR-06)', function (): void {
    webhooksOn();
    warehouse(['low_stock_enabled' => true]);
    sales(['low_stock_threshold' => 3]);
    $endpoint = webhookEndpoint();
    $rule = automationRule(AutomationTrigger::LowStock, [['type' => 'send_webhook', 'endpoint_id' => $endpoint->id]]);
    Queue::fake([DeliverWebhook::class, CollectStockWebhooks::class]);
    $unit = sellable(['stock_qty' => 9]);

    foreach (range(1, 5) as $i) {
        app(StockService::class)->setStock($unit, 1);
        app(StockService::class)->setStock($unit, 9);
    }

    expect(AutomationRun::query()->count())->toBe(1)->and(WebhookDelivery::query()->where('event', 'automation.fired')->count())->toBe(1);
});

it('runs nothing while off and does not catch up later (AR-01)', function (): void {
    automationOn(['automation_enabled' => false]);
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']]);
    automationOrder();
    automationOn();
    app(RuleRunner::class)->run($rule->id, AutomationTrigger::OrderStatusChanged, 'order', 1, 'x');

    expect(AutomationRun::query()->count())->toBe(0);
    Mail::assertNotSent(AutomationNoticeMail::class);
});

it('purges the journal after its term but keeps «once per request» (AR-07)', function (): void {
    $rule = automationRule(AutomationTrigger::OrderTotalReached, [['type' => 'notify_email', 'to' => 'shop']], ['total_from' => '1.00']);
    $old = AutomationRun::factory()->create(['automation_rule_id' => $rule->id, 'created_at' => now()->subDays(31)]);
    $once = AutomationRun::factory()->create(['automation_rule_id' => $rule->id, 'event' => 'order_total_reached', 'event_key' => 'total', 'created_at' => now()->subDays(31)]);
    $fresh = AutomationRun::factory()->create(['automation_rule_id' => $rule->id]);

    $this->artisan('shop:cleanup')->assertSuccessful();

    expect(AutomationRun::query()->pluck('id')->all())->toBe([$once->id, $fresh->id]);
});

it('forgets the cached rules only after the change is committed (AR-05, NF-176)', function (): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']], [], ['is_active' => false]);
    $index = app(AutomationRuleIndex::class);

    foreach ([fn () => $rule->update(['is_active' => true]), fn () => $rule->delete()] as $change) {
        $index->of(AutomationTrigger::OrderCreated);

        DB::transaction(function () use ($change): void {
            $change();
            // Another process would still cache the old rows here.
            expect(Cache::has(AutomationRuleIndex::key()))->toBeTrue();
        });

        expect(Cache::has(AutomationRuleIndex::key()))->toBeFalse();
    }

    expect(AutomationRule::query()->count())->toBe(0);
});

it('sends the request as the earlier actions of the run left it (WH-03, AR-04)', function (): void {
    webhooksOn();
    $endpoint = webhookEndpoint([WebhookEvent::OrderCreated], ['events' => []]);
    $tag = orderTag();
    $manager = User::factory()->create();
    $rule = automationRule(AutomationTrigger::OrderCreated, [
        ['type' => 'add_tag', 'tag_id' => $tag->id],
        ['type' => 'assign_manager', 'mode' => 'user', 'user_id' => $manager->id],
        ['type' => 'send_webhook', 'endpoint_id' => $endpoint->id],
    ]);
    Queue::fake([RunAutomationRule::class, DeliverWebhook::class]);
    $order = automationOrder();
    $version = (int) $order->version;

    $this->travel(5)->minutes();
    runAutomation($rule->id, $order);

    $order->refresh();
    $data = json_decode((string) WebhookDelivery::query()->where('event', 'automation.fired')->sole()->payload, true)['data'];
    expect((int) $order->version)->toBeGreaterThan($version)
        ->and($data['version'])->toBe((int) $order->version)
        ->and($data['updated_at'])->toBe($order->updated_at->format(DateTimeInterface::ATOM))
        ->and($data['tags'])->toBe([$tag->name]);
});

it('mails a letter about a request only to staff who may see requests (AR-04, TF-13)', function (): void {
    $seller = User::factory()->withPermissions(['orders.view'])->create(['email' => 'seller@example.com']);
    $editor = User::factory()->withPermissions(['products.view'])->create(['email' => 'editor@example.com']);
    $mixed = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'staff', 'user_ids' => [$seller->id, $editor->id]]]);
    $blind = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'staff', 'user_ids' => [$editor->id]]]);

    automationOrder();

    Mail::assertSent(AutomationNoticeMail::class, 1);
    Mail::assertSent(AutomationNoticeMail::class, fn (AutomationNoticeMail $mail): bool => $mail->hasTo('seller@example.com'));
    expect(runOf($mixed)->results[0]['code'])->toBe('queued')
        ->and(runOf($blind)->results[0]['code'])->toBe('recipient_not_found');
});

it('leaves no stale list when a reader loaded the rules before a change and cached them after it (NF-176)', function (): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']]);
    $index = app(AutomationRuleIndex::class);
    $before = AutomationRuleIndex::key();

    $rule->update(['is_active' => false]);
    // The slow reader writes what it loaded before the change.
    Cache::put($before, [['id' => $rule->id, 'trigger' => 'order_created', 'conditions' => [], 'paused_until' => null]], 3600);

    expect($index->of(AutomationTrigger::OrderCreated))->toBe([]);
});

it('tells the staff who manage rules about a paused rule in the panel, whatever the shop notices are (AR-06)', function (): void {
    $keeper = User::factory()->withPermissions(['automation_rules.manage'])->create();
    $other = User::factory()->withPermissions(['orders.view'])->create();
    automationOn(['automation_hourly_cap' => 1]);
    $settings = app(NotificationSettings::class);
    $settings->notify_shop_email = false;
    $settings->notify_shop_telegram = false;
    $settings->save();
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => 'notify_email', 'to' => 'shop']]);

    foreach (range(1, 3) as $unused) {
        automationOrder();
    }

    expect($rule->refresh()->paused_until)->not->toBeNull()
        ->and($keeper->notifications()->count())->toBe(1)
        ->and($keeper->notifications()->first()->data['title'])->toBe(__('automation.notice.paused_title', ['name' => $rule->name]))
        ->and($other->notifications()->count())->toBe(0);
});
