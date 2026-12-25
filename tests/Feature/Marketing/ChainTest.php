<?php

declare(strict_types=1);

use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Enums\OrderStatus;
use App\Enums\ReturnState;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Jobs\RecalculateCustomerStats;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use App\Models\CustomerStat;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Marketing\FrequencyCap;
use App\Services\Marketing\MarketingDispatcher;
use App\Services\Marketing\MarketingSender;
use App\Services\Marketing\Reengagement;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

/*
 * TC-01…TC-11: the three trigger chains.
 */

beforeEach(function (): void {
    // Inside the send window.
    $this->travelTo(now()->setTime(12, 0));
    Queue::fake();
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

/** @param  array<string, mixed>  $values */
function chainsOn(string $chain, array $values = [], int $enabledDaysAgo = 0): void
{
    marketingSettings($values + [
        'chains_enabled' => true, 'chain_'.$chain.'_enabled' => true, 'mailings_enabled' => false,
        'chain_enabled_at' => [$chain => now()->subDays($enabledDaysAgo)->toIso8601String()],
    ]);
}

function plan(): int
{
    return app(Reengagement::class)->run()['planned'];
}

function deliver(MarketingMessage $message): MarketingMessage
{
    $message->forceFill(['status' => MarketingMessageStatus::Sending, 'claimed_at' => now()])->save();
    app(MarketingSender::class)->send($message->id);

    return $message->fresh();
}

function chainOrder(Customer $customer, int $daysAgo, ?Product $product = null): Order
{
    $order = Order::factory()->status(OrderStatus::Completed)->create(['customer_id' => $customer->id]);
    $order->forceFill(['completed_at' => now()->subDays($daysAgo), 'created_at' => now()->subDays($daysAgo)])->save();
    $product ??= Product::factory()->create();
    OrderItem::factory()->forProduct($product)->create(['order_id' => $order->id]);
    CustomerStat::query()->updateOrCreate(['customer_id' => $customer->id], [
        'orders_count' => 1, 'orders_total' => 100, 'last_order_at' => now()->subDays($daysAgo), 'last_order_id' => $order->id,
    ]);

    return $order;
}

it('plans nothing while the general or the own switch is off (TC-01, TC-11)', function (): void {
    chainOrder(consenting(), 100);
    consenting(attributes: ['email_verified_at' => now()->subHours(3)]);
    chainsOn('winback', ['chains_enabled' => false], 1);
    DB::enableQueryLog();

    expect(plan())->toBe(0);
    expect(array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/(customers|customer_stats|orders)/', $q['query']) === 1))->toBe([]);

    chainsOn('welcome', ['chain_welcome_enabled' => false, 'chain_winback_enabled' => false]);
    expect(plan())->toBe(0);
});

it('welcomes once, only those confirmed after the chain was switched on (TC-02)', function (): void {
    chainsOn('welcome', enabledDaysAgo: 2);
    $old = consenting(attributes: ['email_verified_at' => now()->subDays(3)]);
    consenting(attributes: ['email_verified_at' => now()->subMinutes(30)]);
    $new = consenting(attributes: ['email_verified_at' => now()->subHours(2)]);
    $new->forceFill(['marketing_email_at' => now()->subHours(2)])->save();
    $late = consenting(attributes: ['email_verified_at' => now()->subHours(5)]);
    $late->forceFill(['marketing_email_at' => now()])->save();

    expect(plan())->toBe(1)->and(plan())->toBe(0);
    $message = MarketingMessage::query()->sole();
    expect($message->customer_id)->toBe($new->id)->and($message->dedupe_key)->toBe('welcome:'.$new->id.':email')->and($old->id)->not->toBe($new->id);
    expect(deliver($message)->status)->toBe(MarketingMessageStatus::Sent);
});

it('writes to the long silent once per pause, within both bounds (TC-03)', function (): void {
    chainsOn('winback');
    $due = consenting();
    $order = chainOrder($due, 90);
    chainOrder(consenting(), 89);
    chainOrder(consenting(), 366);
    $active = consenting();
    chainOrder($active, 100);
    Order::factory()->create(['customer_id' => $active->id]);
    $returned = consenting();
    chainOrder($returned, 100)->forceFill(['return_state' => ReturnState::Full])->save();

    expect(plan())->toBe(1)->and(MarketingMessage::query()->sole()->subject_id)->toBe($order->id);
    expect(deliver(MarketingMessage::query()->sole())->status)->toBe(MarketingMessageStatus::Sent);

    // The one who was not due yet is written to later; the first customer is not written to again for the same pause.
    $this->travel(40)->days();
    expect(plan())->toBe(1)->and(MarketingMessage::query()->where('customer_id', $due->id)->count())->toBe(1);
});

it('repeats an order of the chosen categories with nothing after it (TC-04)', function (): void {
    $category = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $category->id]);
    chainsOn('repeat', ['repeat_category_ids' => [$category->id]], enabledDaysAgo: 1);
    $due = consenting();
    $order = chainOrder($due, 30, Product::factory()->create(['category_id' => $child->id]));
    chainOrder(consenting(), 30);
    chainOrder(consenting(), 29, Product::factory()->create(['category_id' => $category->id]));
    chainOrder(consenting(), 40, Product::factory()->create(['category_id' => $category->id]));
    $newer = consenting();
    chainOrder($newer, 31, Product::factory()->create(['category_id' => $category->id]));
    Order::factory()->inquiry()->create(['customer_id' => $newer->id]);

    expect(plan())->toBe(1)->and(MarketingMessage::query()->sole()->dedupe_key)->toBe('repeat:'.$order->id.':email');

    $message = deliver(MarketingMessage::query()->sole());
    expect($message->status)->toBe(MarketingMessageStatus::Sent);
    signInCustomer($this, $due);
    $this->get('/account/repeat-order')->assertRedirect(route('customer.orders.show', $order->uuid));
});

it('skips the repeat without goods and after a new request (TC-04, TC-06)', function (): void {
    chainsOn('repeat', enabledDaysAgo: 1);
    $first = consenting();
    $product = Product::factory()->create();
    chainOrder($first, 30, $product);
    $second = consenting();
    chainOrder($second, 30);
    plan();
    $product->update(['is_active' => false]);
    Order::factory()->create(['customer_id' => $second->id]);

    $reasons = MarketingMessage::query()->orderBy('customer_id')->get()->map(fn (MarketingMessage $m) => deliver($m)->skip_reason)->all();

    expect($reasons)->toBe([MarketingSkipReason::NothingAvailable, MarketingSkipReason::ConditionNotMet]);
});

it('keeps the daily limit and the frequency cap, welcome first (TC-07, ML-05)', function (): void {
    chainsOn('welcome', ['chains_per_day' => 2]);
    marketingSettings([
        'chains_enabled' => true, 'chain_winback_enabled' => true, 'mailings_enabled' => false,
        'chain_enabled_at' => ['welcome' => now()->subDay()->toIso8601String(), 'winback' => now()->subDay()->toIso8601String()],
    ]);
    $both = consenting(attributes: ['email_verified_at' => now()->subHours(2)]);
    $both->forceFill(['marketing_email_at' => now()->subHours(2)])->save();
    chainOrder($both, 100);
    foreach (range(1, 3) as $ignored) {
        chainOrder(consenting(), 100);
    }

    expect(plan())->toBe(2)->and(plan())->toBe(0)
        ->and(MarketingMessage::query()->where('customer_id', $both->id)->sole()->kind)->toBe(MarketingMessageKind::ChainWelcome);
});

it('keeps the query count of a planner batch flat (NF-118)', function (): void {
    chainsOn('winback');

    foreach (range(1, 3) as $ignored) {
        chainOrder(consenting(), 100);
    }

    DB::enableQueryLog();
    plan();
    $few = count(DB::getQueryLog());
    MarketingMessage::query()->delete();

    foreach (range(1, 12) as $ignored) {
        chainOrder(consenting(), 100);
    }

    DB::flushQueryLog();
    expect(plan())->toBe(15)->and(count(DB::getQueryLog()))->toBeLessThanOrEqual($few);
});

it('sends to the members of the segment of the chain only, checked again at send time (TC-06)', function (): void {
    $segment = CustomerSegment::factory()->create();
    $segment->forceFill(['build_no' => 2])->save();
    chainsOn('winback', ['chain_options' => ['winback' => ['segment_id' => $segment->id]]]);
    $member = consenting();
    chainOrder($member, 100);
    chainOrder(consenting(), 100);
    CustomerSegmentMember::query()->insert(['segment_id' => $segment->id, 'customer_id' => $member->id, 'build_no' => 2]);

    expect(plan())->toBe(1);
    CustomerSegmentMember::query()->delete();
    expect(deliver(MarketingMessage::query()->sole())->skip_reason)->toBe(MarketingSkipReason::NotInSegment);
});

it('stops with an unusable shared code and releases a personal one when nothing is sent (TC-08)', function (): void {
    $shared = PromoCode::factory()->create(['is_active' => false]);
    chainsOn('winback', ['chain_options' => ['winback' => ['promo_mode' => 'shared', 'promo_code_id' => $shared->id]]]);
    chainOrder(consenting(), 100);
    plan();
    expect(deliver(MarketingMessage::query()->sole())->skip_reason)->toBe(MarketingSkipReason::PromoUnavailable);

    MarketingMessage::query()->delete();
    chainsOn('winback', ['chain_options' => ['winback' => ['promo_mode' => 'personal']]]);
    $customer = consenting();
    chainOrder($customer, 100);
    plan();
    MarketingMessage::query()->where('customer_id', '!=', $customer->id)->delete();
    expect(deliver(MarketingMessage::query()->sole())->status)->toBe(MarketingMessageStatus::Sent);
    $code = PromoCode::query()->where('customer_id', $customer->id)->sole();
    expect($code->code)->toStartWith('BACK-')->and($code->is_active)->toBeTrue();

    // A message that is never sent gets no code.
    MarketingMessage::query()->delete();
    PromoCode::query()->where('customer_id', $customer->id)->delete();
    $other = consenting();
    chainOrder($other, 100);
    plan();
    Order::factory()->create(['customer_id' => $other->id]);
    deliver(MarketingMessage::query()->where('customer_id', $other->id)->sole());
    expect(PromoCode::query()->where('customer_id', $other->id)->count())->toBe(0);
});

it('cancels the queue of a chain switched off in the settings and remembers when it started (TC-01, TC-06)', function (): void {
    chainsOn('winback');
    chainOrder(consenting(), 100);
    plan();
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test(ManageReengagementSettings::class)
        ->fillForm(['chain_winback_enabled' => false, 'chain_welcome_enabled' => true])
        ->call('save')->assertHasNoFormErrors();

    $settings = app(ReengagementSettings::class)->refresh();
    expect(MarketingMessage::query()->sole()->status)->toBe(MarketingMessageStatus::Cancelled)
        ->and(array_keys($settings->chain_enabled_at))->toBe(['welcome'])
        ->and($settings->chain_options['welcome']['email'])->toBeTrue()
        ->and($settings->chain_options['winback']['promo_mode'])->toBe('none');
});

it('saves the cart and chain settings with their types (AC-01, TC-01)', function (): void {
    marketingSettings(['mailings_enabled' => false]);

    Livewire::actingAs(User::factory()->admin()->create())->test(ManageReengagementSettings::class)
        ->fillForm([
            'abandoned_cart_enabled' => true, 'abandoned_cart_delay_hours' => '5', 'abandoned_cart_min_total' => '100',
            'chains_enabled' => true, 'winback_days' => '60', 'chain_options.repeat.promo_mode' => 'personal',
            'chain_options.repeat.promo_value' => '10', 'mail_templates_enabled' => true,
        ])
        ->call('save')->assertHasNoFormErrors();

    $settings = app(ReengagementSettings::class)->refresh();
    expect($settings->abandoned_cart_delay_hours)->toBe(5)->and($settings->abandoned_cart_min_total)->toBe('100.00')
        ->and($settings->winback_days)->toBe(60)->and($settings->chain_options['repeat']['promo_value'])->toBe('10.00')
        ->and($settings->mail_templates_enabled)->toBeTrue();
});

it('plans no message twice and keeps the daily limit with two runs at once (NF-119, TC-11)', function (): void {
    // The child process has the real clock.
    $this->travelBack();
    chainsOn('winback', ['chains_per_day' => 3]);

    foreach (range(1, 6) as $ignored) {
        chainOrder(consenting(), 100);
    }

    // The fixtures must be visible to the other process.
    DB::commit();
    $this->committedFixtures = true;
    DB::beginTransaction();
    plan();
    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'reengage', '0'], base_path(), ['QUEUE_CONNECTION' => 'database']);
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();
    DB::beginTransaction();

    expect($child->getOutput())->toBe('OK')
        ->and(MarketingMessage::query()->count())->toBe(3)
        ->and(MarketingMessage::query()->distinct()->count('customer_id'))->toBe(3);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('counts an old completed order without completed_at by the date of CountedOrders (SG-03, TC-04)', function (): void {
    chainsOn('repeat', enabledDaysAgo: 1);
    $customer = consenting();
    $order = chainOrder($customer, 30);
    $order->forceFill(['completed_at' => null])->save();
    OrderStatusHistory::factory()->create(['order_id' => $order->id, 'to_status' => OrderStatus::Completed, 'created_at' => now()->subDays(30)]);

    expect(plan())->toBe(1)->and(deliver(MarketingMessage::query()->sole())->status)->toBe(MarketingMessageStatus::Sent);
    signInCustomer($this, $customer);
    $this->get('/account/repeat-order')->assertRedirect(route('customer.orders.show', $order->uuid));
});

it('computes the figures for chains while segments are off and starts at once when they are switched on (TC-01, SG-04)', function (): void {
    Queue::fake();
    marketingSettings(['mailings_enabled' => false]);

    Livewire::actingAs(User::factory()->admin()->create())->test(ManageReengagementSettings::class)
        ->fillForm(['chains_enabled' => true])
        ->call('save')->assertHasNoFormErrors();

    Queue::assertPushed(RecalculateCustomerStats::class);
    $customer = consenting();
    $order = chainOrder($customer, 100);
    CustomerStat::query()->delete();
    app()->call([new RecalculateCustomerStats(true), 'handle']);

    expect(CustomerStat::query()->find($customer->id)?->last_order_id)->toBe($order->id);
});

it('issues one personal code for a customer written to on both channels (AC-08, TC-08)', function (string $chain): void {
    connectTelegramBot();
    fakeTelegramApi();
    chainsOn($chain, ['welcome_delay_hours' => 0, 'chain_options' => [$chain => ['telegram' => true, 'promo_mode' => 'personal']]], enabledDaysAgo: 1);
    $customer = consenting(telegram: true, attributes: ['email_verified_at' => now()->subHours(2)]);
    $customer->forceFill(['marketing_email_at' => now()->subHours(3), 'marketing_telegram_at' => now()->subHours(3)])->save();

    if ($chain !== 'welcome') {
        chainOrder($customer, $chain === 'winback' ? 100 : 30);
    }

    expect(plan())->toBe(1);
    $sent = MarketingMessage::query()->orderBy('id')->get()->map(fn (MarketingMessage $message): MarketingMessage => deliver($message));

    expect($sent)->toHaveCount(2)
        ->and($sent->pluck('status')->unique()->values()->all())->toBe([MarketingMessageStatus::Sent])
        ->and(PromoCode::query()->where('customer_id', $customer->id)->count())->toBe(1)
        ->and($sent->pluck('promo_code_id')->unique()->all())->toBe([PromoCode::query()->sole()->id]);
})->with(['welcome', 'winback', 'repeat']);

it('takes no order completed longer ago than the term and a week, however long the chain is on (TC-04, D-299)', function (): void {
    chainsOn('repeat', enabledDaysAgo: 200);
    chainOrder(consenting(), 38);
    chainOrder(consenting(), 100);
    $due = chainOrder(consenting(), 36);

    expect(plan())->toBe(1)->and(MarketingMessage::query()->sole()->subject_id)->toBe($due->id);
});

it('does not let a waiting row of a switched-off kind block a customer (ML-05, TC-06)', function (): void {
    chainsOn('winback');
    $customer = consenting();
    chainOrder($customer, 100);
    $stale = queuedMessage($customer, extra: ['kind' => MarketingMessageKind::ChainWelcome]);
    $stale->forceFill(['created_at' => now()->subDays(8)])->save();
    $fresh = queuedMessage($customer, extra: ['kind' => MarketingMessageKind::ChainWelcome]);

    // Past its life it no longer counts; within it, it still does.
    expect(app(FrequencyCap::class)->blocked([$customer->id]))->toBe([$customer->id]);
    $fresh->delete();
    expect(app(FrequencyCap::class)->blocked([$customer->id]))->toBe([]);

    // The planner cancels what is left of the switched-off chain first.
    queuedMessage($customer, extra: ['kind' => MarketingMessageKind::ChainWelcome]);

    expect(plan())->toBe(1)->and($stale->fresh()->status)->toBe(MarketingMessageStatus::Cancelled)
        ->and(MarketingMessage::query()->where('kind', MarketingMessageKind::ChainWelcome->value)->where('status', 'queued')->count())->toBe(0);
});

it('lets the dispatcher drop outdated rows of switched-off kinds (ML-04)', function (): void {
    marketingSettings(['send_from' => '00:00', 'send_to' => '23:59']);
    $row = queuedMessage(consenting(), extra: ['kind' => MarketingMessageKind::ChainWinback]);
    $row->forceFill(['created_at' => now()->subDays(8)])->save();

    app(MarketingDispatcher::class)->run();

    expect($row->fresh()->skip_reason)->toBe(MarketingSkipReason::Expired);
});

it('counts no statistics on the settings page for switched-off features (NF-118)', function (): void {
    marketingSettings(['mailings_enabled' => false]);
    DB::enableQueryLog();

    Livewire::actingAs(User::factory()->admin()->create())->test(ManageReengagementSettings::class)->assertOk();

    expect(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'promo_link_stats')))->toBe([]);
});

it('keeps the send job of «Повторите заказ» with several products within its query budget (NF-118)', function (string $mode, int $budget): void {
    chainsOn('repeat', ['customer_interval_days' => 0]);
    $settings = app(ReengagementSettings::class);
    $settings->chain_options = ['repeat' => ['email' => true, 'telegram' => false, 'promo_mode' => $mode, 'promo_type' => 'percent', 'promo_value' => '5', 'promo_days' => 7]] + $settings->chain_options;
    $settings->save();
    $days = app(ReengagementSettings::class)->repeat_days;
    $send = function () use ($days): int {
        $order = chainOrder(consenting(), $days);

        foreach (range(1, 4) as $i) {
            OrderItem::factory()->forProduct(sellable(['stock_qty' => 5]), 1)->create(['order_id' => $order->id]);
        }

        plan();
        $message = MarketingMessage::query()->latest('id')->firstOrFail();
        DB::table('marketing_messages')->where('id', $message->id)->update(['status' => 'sending', 'claimed_at' => now()]);
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MarketingSender::class)->send($message->id);
        DB::disableQueryLog();
        expect($message->fresh()->status)->toBe(MarketingMessageStatus::Sent);

        return count(DB::getQueryLog());
    };
    $send();

    expect($send())->toBeLessThanOrEqual($budget);
})->with(['without a code' => ['none', 15], 'with a personal code' => ['personal', 25]]);
