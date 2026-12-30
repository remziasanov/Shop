<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\ReturnState;
use App\Enums\SegmentBuildStart;
use App\Enums\SegmentBuildState;
use App\Exceptions\SegmentException;
use App\Jobs\BuildSegment;
use App\Jobs\CountSegmentPreview;
use App\Jobs\RecalculateCustomerStats;
use App\Models\AdminAuditEntry;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerSegment;
use App\Models\CustomerStat;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\OrderLinker;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\ReengagementState;
use App\Services\Segments\CustomerStatsCalculator;
use App\Services\Segments\SegmentBuilder;
use App\Services\Segments\SegmentConditions;
use App\Services\Segments\SegmentMembers;
use App\Services\Segments\SegmentPreview;
use App\Services\Segments\SegmentQuery;
use App\Services\Segments\SegmentService;
use App\Settings\ReengagementSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * SG-01…SG-08, SG-12…SG-14: segments, their figures and builds.
 */

beforeEach(function (): void {
    marketingSettings(['segments_enabled' => true, 'mailings_enabled' => false, 'consent_enabled' => false]);
});

/** A counted order (completed, not returned) of the customer. */
function completedOrder(Customer $customer, string $total = '100.00', int $daysAgo = 0, array $attributes = [], ?OrderChannel $channel = null): Order
{
    $order = Order::factory()->order()->status(OrderStatus::Completed)
        ->channel($channel ?? OrderChannel::Web)
        ->create(['customer_id' => $customer->id, 'total' => $total]);
    $order->forceFill($attributes + ['completed_at' => now()->subDays($daysAgo)])->save();

    return $order;
}

function calculateStats(): void
{
    app(ReengagementState::class)->write(['stats_calculated_at' => now()->toDateTimeString()]);
    app(CustomerStatsCalculator::class)->calculate(Customer::query()->pluck('id')->map(fn ($id): int => (int) $id)->all());
}

/**
 * @param  list<array<string, mixed>>  $conditions
 * @return list<int>
 */
function matching(array $conditions): array
{
    return app(SegmentQuery::class)->customers(SegmentConditions::fromArray($conditions))
        ->orderBy('customers.id')->pluck('customers.id')->map(fn ($id): int => (int) $id)->all();
}

/** @param  list<array<string, mixed>>  $conditions */
function builtSegment(array $conditions, string $name = 'demo'): CustomerSegment
{
    return app(SegmentService::class)->save(User::factory()->admin()->create(), null, ['name' => $name, 'conditions' => $conditions])->refresh();
}

/** @return list<int> */
function memberIds(CustomerSegment $segment): array
{
    return app(SegmentMembers::class)->query($segment->id)->orderBy('customers.id')->pluck('customers.id')->map(fn ($id): int => (int) $id)->all();
}

it('refuses unknown conditions, extra fields and values outside the lists (SG-02, SG-03)', function (mixed $conditions): void {
    expect(fn () => SegmentConditions::fromArray($conditions))->toThrow(SegmentException::class);
})->with([
    'empty' => [[]],
    'unknown type' => [[['type' => 'city', 'value' => 'x']]],
    'extra field' => [[['type' => 'orders_count', 'from' => 1, 'sql' => '1=1']]],
    'bad channel' => [[['type' => 'channel', 'channels' => ['manual']]]],
    'bad consent' => [[['type' => 'consent', 'value' => 'sms']]],
    'reversed range' => [[['type' => 'orders_total', 'from' => 5, 'to' => 1]]],
    'no bounds' => [[['type' => 'orders_count']]],
    'bad date' => [[['type' => 'registered', 'mode' => 'between', 'from' => '2026-02-30', 'to' => '2026-03-01']]],
    'too many products' => [[['type' => 'bought_product', 'product_ids' => range(1, 21)]]],
    'eleven' => [array_fill(0, 11, ['type' => 'orders_count', 'from' => 1])],
    'not a list' => [['type' => 'orders_count']],
    'string boolean' => [[['type' => 'has_telegram', 'value' => 'yes']]],
]);

it('keeps the base condition out of every segment (SG-05)', function (): void {
    $ok = Customer::factory()->create();
    Customer::factory()->unverified()->create();
    Customer::factory()->blocked()->create();
    Customer::factory()->create()->forceFill(['deletion_requested_at' => now()])->save();
    Customer::factory()->create()->forceFill(['anonymized_at' => now()])->save();

    expect(matching([['type' => 'consent', 'value' => 'none']]))->toBe([$ok->id]);
});

it('selects by group, registration, telegram and consent (SG-03)', function (): void {
    $old = Customer::factory()->create(['created_at' => now()->subDays(40)]);
    $new = Customer::factory()->create(['created_at' => now()->subDays(29)]);
    $wholesale = Customer::factory()->inGroup($vip = CustomerGroup::factory()->create())->create(['created_at' => now()->subDays(100)]);
    $old->forceFill(['marketing_email_at' => now()])->save();
    $new->forceFill(['marketing_telegram_at' => now()])->save();
    TelegramAccount::factory()->chatStarted()->create()->forceFill(['customer_id' => $new->id])->save();
    TelegramAccount::factory()->create(['chat_started_at' => null])->forceFill(['customer_id' => $old->id])->save();

    expect(matching([['type' => 'group', 'group_ids' => [$vip->id]]]))->toBe([$wholesale->id])
        ->and(matching([['type' => 'registered', 'mode' => 'within', 'days' => 30]]))->toBe([$new->id])
        ->and(matching([['type' => 'registered', 'mode' => 'before', 'days' => 30]]))->toBe([$old->id, $wholesale->id])
        ->and(matching([['type' => 'registered', 'mode' => 'between', 'from' => now()->subDays(40)->format('Y-m-d'), 'to' => now()->subDays(29)->format('Y-m-d')]]))->toBe([$old->id, $new->id])
        ->and(matching([['type' => 'has_telegram', 'value' => true]]))->toBe([$new->id])
        ->and(matching([['type' => 'has_telegram', 'value' => false]]))->toBe([$old->id, $wholesale->id])
        ->and(matching([['type' => 'consent', 'value' => 'email']]))->toBe([$old->id])
        ->and(matching([['type' => 'consent', 'value' => 'telegram']]))->toBe([$new->id])
        ->and(matching([['type' => 'consent', 'value' => 'any']]))->toBe([$old->id, $new->id])
        ->and(matching([['type' => 'consent', 'value' => 'none']]))->toBe([$wholesale->id]);
});

it('counts completed, not fully returned orders and redeemed reservations only (SG-03, SG-04)', function (): void {
    $buyer = Customer::factory()->create();
    completedOrder($buyer, '1000.00', 10);
    completedOrder($buyer, '500.50', 5, ['return_state' => ReturnState::Partial->value, 'returned_amount' => '100.25'], OrderChannel::Telegram);
    completedOrder($buyer, '9999.00', 1, ['return_state' => ReturnState::Full->value, 'returned_amount' => '9999.00']);
    Order::factory()->order()->status(OrderStatus::Cancelled)->create(['customer_id' => $buyer->id, 'total' => '700.00']);
    Order::factory()->reservation()->create(['customer_id' => $buyer->id, 'total' => '800.00']);
    Order::factory()->inquiry()->status(OrderStatus::Closed)->create(['customer_id' => $buyer->id])->forceFill(['completed_at' => now()])->save();
    $redeemed = Order::factory()->reservation()->status(OrderStatus::Completed)->create(['customer_id' => $buyer->id, 'total' => '10.00']);
    $redeemed->forceFill(['completed_at' => now()->subDays(20)])->save();
    $none = Customer::factory()->create();

    calculateStats();
    $stat = CustomerStat::query()->findOrFail($buyer->id);

    expect([$stat->orders_count, $stat->orders_total])->toBe([3, 100000 + 40025 + 1000])
        ->and($stat->first_order_at->toDateString())->toBe(now()->subDays(20)->toDateString())
        ->and($stat->last_order_at->toDateString())->toBe(now()->subDays(5)->toDateString())
        ->and($stat->last_order_id)->toBe($redeemed->id)
        ->and($stat->last_channel)->toBe('web')
        ->and(CustomerStat::query()->findOrFail($none->id)->orders_count)->toBe(0);
});

it('counts a completed request without completed_at by its history date, else its own date (SG-03)', function (): void {
    [$historic, $logged, $open] = [Customer::factory()->create(), Customer::factory()->create(), Customer::factory()->create()];
    $product = Product::factory()->create();
    // Completed before stage 27: no `completed_at`.
    $old = Order::factory()->order()->status(OrderStatus::Completed)->create(['customer_id' => $historic->id, 'total' => '250.00', 'created_at' => now()->subDays(40)]);
    OrderItem::factory()->create(['order_id' => $old->id, 'product_id' => $product->id]);
    $redeemed = Order::factory()->reservation()->status(OrderStatus::Completed)->create(['customer_id' => $logged->id, 'total' => '90.00', 'created_at' => now()->subDays(400)]);
    $redeemed->statusHistory()->create(['from_status' => 'reserved', 'to_status' => OrderStatus::Completed->value, 'created_at' => now()->subDays(10)]);
    Order::factory()->order()->create(['customer_id' => $open->id, 'total' => '10.00']);

    calculateStats();
    $stat = CustomerStat::query()->findOrFail($historic->id);

    expect([$stat->orders_count, $stat->orders_total])->toBe([1, 25000])
        ->and($stat->last_order_at->toDateString())->toBe(now()->subDays(40)->toDateString())
        ->and(CustomerStat::query()->findOrFail($logged->id)->last_order_at->toDateString())->toBe(now()->subDays(10)->toDateString())
        ->and(matching([['type' => 'orders_count', 'from' => 0, 'to' => 0]]))->toBe([$open->id])
        ->and(matching([['type' => 'last_order', 'mode' => 'within', 'days' => 60]]))->toBe([$historic->id, $logged->id])
        ->and(matching([['type' => 'last_order', 'mode' => 'within', 'days' => 30]]))->toBe([$logged->id])
        ->and(matching([['type' => 'bought_product', 'product_ids' => [$product->id], 'days' => 60]]))->toBe([$historic->id])
        ->and(matching([['type' => 'bought_product', 'product_ids' => [$product->id], 'days' => 30]]))->toBe([])
        ->and(DB::table('orders')->whereNotNull('completed_at')->count())->toBe(0);
});

it('selects by order figures with inclusive bounds (SG-03)', function (): void {
    [$none, $one, $three] = [Customer::factory()->create(), Customer::factory()->create(), Customer::factory()->create()];
    completedOrder($one, '30000.00', 100, [], OrderChannel::Pwa);
    completedOrder($three, '10.00', 60);
    completedOrder($three, '10.00', 40);
    completedOrder($three, '10.00', 2, [], OrderChannel::Telegram);
    calculateStats();
    // A customer registered after the calculation has no row and counts as zero.
    $late = Customer::factory()->create();

    expect(matching([['type' => 'orders_count', 'from' => 0, 'to' => 0]]))->toBe([$none->id, $late->id])
        ->and(matching([['type' => 'orders_count', 'to' => 1]]))->toBe([$none->id, $one->id, $late->id])
        ->and(matching([['type' => 'orders_count', 'from' => 3]]))->toBe([$three->id])
        ->and(matching([['type' => 'orders_count', 'from' => 1, 'to' => 1]]))->toBe([$one->id])
        ->and(matching([['type' => 'orders_total', 'from' => 3_000_000]]))->toBe([$one->id])
        ->and(matching([['type' => 'orders_total', 'from' => 3000, 'to' => 3000]]))->toBe([$three->id])
        ->and(matching([['type' => 'last_order', 'mode' => 'within', 'days' => 90]]))->toBe([$three->id])
        ->and(matching([['type' => 'last_order', 'mode' => 'before', 'days' => 90]]))->toBe([$one->id])
        ->and(matching([['type' => 'channel', 'channels' => ['pwa', 'telegram']]]))->toBe([$one->id, $three->id])
        // «and» between conditions.
        ->and(matching([['type' => 'channel', 'channels' => ['pwa', 'telegram']], ['type' => 'orders_count', 'from' => 2]]))->toBe([$three->id]);
});

it('selects by bought products and categories with subcategories (SG-03)', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $coffee = Product::factory()->create(['category_id' => $child->id]);
    $tea = Product::factory()->create();
    [$first, $second, $returned] = [Customer::factory()->create(), Customer::factory()->create(), Customer::factory()->create()];

    foreach ([[$first, $coffee, 50, []], [$second, $tea, 5, []], [$returned, $coffee, 5, ['return_state' => ReturnState::Full->value]]] as [$customer, $product, $daysAgo, $extra]) {
        OrderItem::factory()->create(['order_id' => completedOrder($customer, '10.00', $daysAgo, $extra)->id, 'product_id' => $product->id]);
    }

    expect(matching([['type' => 'bought_category', 'category_ids' => [$parent->id]]]))->toBe([$first->id])
        ->and(matching([['type' => 'bought_category', 'category_ids' => [$parent->id], 'days' => 30]]))->toBe([])
        // «or» inside one condition.
        ->and(matching([['type' => 'bought_product', 'product_ids' => [$coffee->id, $tea->id]]]))->toBe([$first->id, $second->id])
        ->and(matching([['type' => 'bought_product', 'product_ids' => [$coffee->id, $tea->id], 'days' => 30]]))->toBe([$second->id]);
});

it('builds the members, shows the same number as the preview and keeps the former build until the swap (SG-05, SG-07)', function (): void {
    $customers = Customer::factory()->count(3)->create();
    $segment = builtSegment([['type' => 'consent', 'value' => 'none']]);

    expect($segment->members_count)->toBe(3)->and($segment->build_no)->toBe(1)->and($segment->build_state)->toBe(SegmentBuildState::Idle)
        ->and(memberIds($segment))->toBe($customers->pluck('id')->all());

    $actor = User::factory()->admin()->create();
    $preview = app(SegmentPreview::class);
    $result = $preview->result($actor, $preview->start($actor, SegmentConditions::fromArray($segment->conditions)));

    expect($result['count'])->toBe(3)->and($result['sample'])->toHaveCount(3)->and($result['sample'][0]['email'])->toContain('***');

    // A second build is started but not finished: the readers see the first one.
    $customers[0]->forceFill(['marketing_email_at' => now()])->save();
    Queue::fake();
    app(SegmentBuilder::class)->start($segment);
    $token = DB::table('customer_segments')->value('build_token');
    Queue::assertPushed(BuildSegment::class, fn (BuildSegment $job): bool => $job->token === $token);
    expect(memberIds($segment))->toHaveCount(3)
        ->and(app(SegmentMembers::class)->contains($segment->id, $customers[0]->id))->toBeTrue();

    // An interrupted step leaves rows of the pending build; the repeat makes no duplicates.
    DB::table('customer_segment_members')->insert(['segment_id' => $segment->id, 'customer_id' => $customers[0]->id, 'build_no' => 2]);
    (new BuildSegment($segment->id, $token))->handle(app(SegmentBuilder::class));
    $segment->refresh();

    expect($segment->build_no)->toBe(2)->and($segment->members_count)->toBe(2)
        ->and(DB::table('customer_segment_members')->count())->toBe(2)
        ->and(app(SegmentMembers::class)->contains($segment->id, $customers[0]->id))->toBeFalse();
});

it('lets a newer build supersede an older one without losing its rows, and marks a silent one failed (SG-05, SG-06)', function (): void {
    // Three ranges of ids, so that a chain has a continuation.
    $ids = [1, 1500, 3000];

    foreach ($ids as $id) {
        Customer::factory()->create(['id' => $id]);
    }

    $segment = builtSegment([['type' => 'consent', 'value' => 'none']]);
    Queue::fake();
    $builder = app(SegmentBuilder::class);

    // A inserts its first range, B starts and inserts its own.
    $builder->start($segment);
    $first = DB::table('customer_segments')->value('build_token');
    $nextFirst = $builder->step($segment->id, $first, 0, microtime(true));
    $builder->start($segment->refresh());
    $second = DB::table('customer_segments')->value('build_token');
    $next = $builder->step($segment->id, $second, 0, microtime(true));

    while ($next === 0) {
        $next = $builder->step($segment->id, $second, $next, microtime(true));
    }

    // The stale continuation of A writes and removes nothing.
    $rows = DB::table('customer_segment_members')->count();

    expect($builder->step($segment->id, $first, $nextFirst, microtime(true) + 5))->toBeNull()
        ->and($builder->step($segment->id, $first, 0, microtime(true) + 5))->toBeNull()
        ->and(DB::table('customer_segment_members')->count())->toBe($rows)
        ->and($segment->refresh()->build_state)->toBe(SegmentBuildState::Building);

    while ($next !== null) {
        $next = $builder->step($segment->id, $second, $next, microtime(true) + 5);
    }

    expect($segment->refresh()->members_count)->toBe(3)
        ->and(memberIds($segment))->toBe($ids)
        ->and(DB::table('customer_segment_members')->count())->toBe(3);

    $builder->start($segment);

    expect($builder->markStale())->toBe(0);

    $this->travel(31)->minutes();

    expect($builder->markStale())->toBe(1)->and($segment->refresh()->build_state)->toBe(SegmentBuildState::Failed)
        ->and(memberIds($segment))->toBe($ids);
});

it('publishes every member after a stale chain ran between the steps of the newer one (SG-05)', function (): void {
    Customer::factory()->count(30)->create();
    DB::table('customers')->where('id', '>', 10)->where('id', '<=', 20)->update(['id' => DB::raw('id + 1500')]);
    DB::table('customers')->where('id', '>', 20)->where('id', '<=', 30)->update(['id' => DB::raw('id + 3000')]);
    $segment = CustomerSegment::factory()->create(['conditions' => [['type' => 'consent', 'value' => 'none']]]);
    $builder = app(SegmentBuilder::class);
    Queue::fake();

    $builder->start($segment);
    $first = DB::table('customer_segments')->value('build_token');
    $nextFirst = $builder->step($segment->id, $first, 0, microtime(true));
    $builder->start($segment);
    $second = DB::table('customer_segments')->value('build_token');
    $next = $builder->step($segment->id, $second, 0, microtime(true));
    $next = $builder->step($segment->id, $second, (int) $next, microtime(true));
    $builder->step($segment->id, $first, (int) $nextFirst, microtime(true) + 5);

    while ($next !== null) {
        $next = $builder->step($segment->id, $second, $next, microtime(true) + 5);
    }

    $expected = app(SegmentQuery::class)->customers(SegmentConditions::fromArray($segment->refresh()->conditions))->count();

    expect($segment->members_count)->toBe($expected)->and(memberIds($segment))->toHaveCount($expected);
});

it('leaves the rows of a build that started while the cleanup was running (SG-05, NF-117)', function (): void {
    Customer::factory()->create(['id' => 1]);
    Customer::factory()->create(['id' => 1500]);
    $segment = builtSegment([['type' => 'consent', 'value' => 'none']]);
    Queue::fake();
    $builder = app(SegmentBuilder::class);
    $next = null;
    $started = false;

    // The cleanup has read its list of idle segments; a build starts and inserts before the rows are removed.
    DB::listen(function (QueryExecuted $query) use ($builder, $segment, &$next, &$started): void {
        if ($started || ! str_contains($query->sql, 'customer_segments') || ! str_contains($query->sql, 'build_state') || ! str_contains($query->sql, '!=')) {
            return;
        }

        $started = true;
        $builder->start($segment);
        $next = $builder->step($segment->id, DB::table('customer_segments')->value('build_token'), 0, microtime(true));
    });

    $removed = $builder->purgeOldBuilds(microtime(true) + 5);

    expect($started)->toBeTrue()->and($removed)->toBe(0)
        ->and(DB::table('customer_segment_members')->where('build_no', $segment->build_no + 1)->count())->toBe(1);

    $token = DB::table('customer_segments')->value('build_token');

    while ($next !== null) {
        $next = $builder->step($segment->id, $token, $next, microtime(true) + 5);
    }

    expect(memberIds($segment))->toBe([1, 1500]);
});

it('continues a build over ranges of ids in separate steps (SG-05)', function (): void {
    Customer::factory()->create(['id' => 1]);
    Customer::factory()->create(['id' => 2500]);
    Queue::fake();
    $segment = builtSegment([['type' => 'consent', 'value' => 'none']]);
    $token = DB::table('customer_segments')->value('build_token');
    $builder = app(SegmentBuilder::class);

    $after = 0;
    $steps = 0;

    while ($after !== null) {
        $after = $builder->step($segment->id, $token, $after, 0.0);
        $steps++;
    }

    expect($steps)->toBe(4)->and($segment->refresh()->members_count)->toBe(2);
});

it('excludes a segment that refers to something deleted from the builds (SG-03)', function (): void {
    Customer::factory()->create();
    $category = Category::factory()->create();
    $segment = builtSegment([['type' => 'bought_category', 'category_ids' => [$category->id]]]);
    $category->delete();

    expect(app(SegmentBuilder::class)->start($segment))->toBe(SegmentBuildStart::Broken)
        ->and(fn () => builtSegment([['type' => 'bought_category', 'category_ids' => [$category->id]]], 'other'))->toThrow(SegmentException::class);
});

it('calculates the figures first when they were never calculated, then builds (SG-06)', function (): void {
    completedOrder($buyer = Customer::factory()->create());
    Customer::factory()->create();

    $segment = builtSegment([['type' => 'orders_count', 'from' => 1]]);

    expect(app(ReengagementSettings::class)->refresh()->stats_calculated_at)->not->toBeNull()
        ->and(memberIds($segment))->toBe([$buyer->id]);
});

it('recalculates only changed customers at night, including cancellations, returns, linked and anonymized ones (SG-06)', function (): void {
    $buyer = Customer::factory()->create();
    $order = completedOrder($buyer);
    $untouched = Customer::factory()->create();
    completedOrder($untouched);
    $this->travel(1)->hours();
    $this->artisan('shop:segments')->assertSuccessful();

    expect(CustomerStat::query()->findOrFail($buyer->id)->orders_count)->toBe(1);

    $this->travel(1)->hours();
    CustomerStat::query()->whereKey($untouched->id)->update(['orders_count' => 99]);
    $order->forceFill(['return_state' => ReturnState::Full->value])->save();
    $guest = completedOrder(Customer::factory()->create());
    $linkTo = Customer::factory()->create(['email' => 'linked@example.test']);
    $guest->forceFill(['customer_id' => null, 'customer_email' => 'linked@example.test'])->save();
    app(OrderLinker::class)->link($linkTo);
    $this->artisan('shop:segments')->assertSuccessful();

    expect(CustomerStat::query()->findOrFail($buyer->id)->orders_count)->toBe(0)
        ->and(CustomerStat::query()->findOrFail($linkTo->id)->orders_count)->toBe(1)
        ->and(CustomerStat::query()->findOrFail($untouched->id)->orders_count)->toBe(99);

    app(CustomerAnonymizer::class)->anonymize($linkTo);

    expect(CustomerStat::query()->whereKey($linkTo->id)->exists())->toBeFalse();
});

it('does nothing while segments and chains are off (SG-01, NF-115)', function (): void {
    marketingSettings(['segments_enabled' => false, 'consent_enabled' => false, 'mailings_enabled' => false]);
    completedOrder(Customer::factory()->create());
    Queue::fake();
    DB::enableQueryLog();
    $this->artisan('shop:segments')->assertSuccessful();

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => ! str_contains($q['query'], 'settings')))->toBeEmpty()
        ->and(app(CustomerStatsCalculator::class)->calculate([1]))->toBe(0)
        ->and(CustomerStat::query()->count())->toBe(0);
    Queue::assertNothingPushed();

    // TC-01: chains need the figures even without segments.
    marketingSettings(['segments_enabled' => false, 'chains_enabled' => true]);
    $this->artisan('shop:segments')->assertSuccessful();
    Queue::assertPushed(RecalculateCustomerStats::class);
});

it('checks the switch and the rights in the services (SG-01, NF-116)', function (): void {
    $manager = User::factory()->manager()->create();
    $segment = CustomerSegment::factory()->create();
    $service = app(SegmentService::class);

    foreach ([
        fn () => $service->save($manager, null, ['name' => 'x', 'conditions' => [['type' => 'orders_count', 'from' => 1]]]),
        fn () => $service->save($manager, $segment, ['name' => 'x', 'conditions' => $segment->conditions]),
        fn () => $service->delete($manager, $segment),
        fn () => $service->rebuild($manager, $segment),
        fn () => $service->recalculateStats($manager),
        fn () => $service->addPresets($manager),
        fn () => app(SegmentPreview::class)->start($manager, SegmentConditions::fromArray($segment->conditions)),
    ] as $call) {
        expect($call)->toThrow(AuthorizationException::class);
    }

    marketingSettings(['segments_enabled' => false]);

    expect(fn () => $service->delete(User::factory()->admin()->create(), $segment))->toThrow(AuthorizationException::class);
});

it('adds the six ready segments once and journals every change (SG-12, SG-13)', function (): void {
    $admin = User::factory()->admin()->create();
    $service = app(SegmentService::class);

    expect($service->addPresets($admin))->toBe(6)->and($service->addPresets($admin))->toBe(0)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::SegmentCreated->value)->count())->toBe(6);

    $segment = CustomerSegment::query()->firstOrFail();
    $service->save($admin, $segment, ['name' => 'renamed', 'conditions' => $segment->conditions]);
    $service->delete($admin, $segment);

    expect(AdminAuditEntry::query()->whereIn('action', [AuditAction::SegmentUpdated->value, AuditAction::SegmentDeleted->value])->count())->toBe(2)
        ->and(fn () => $service->save($admin, null, ['name' => 'Один заказ', 'conditions' => [['type' => 'orders_count', 'from' => 1]]]))->toThrow(SegmentException::class);
});

it('refuses the 51st segment (SG-02)', function (): void {
    CustomerSegment::factory()->count(50)->sequence(fn ($s): array => ['name' => 'demo '.$s->index])->create();

    expect(fn () => builtSegment([['type' => 'orders_count', 'from' => 1]], 'one more'))->toThrow(SegmentException::class);
});

it('counts a large base in the queue (SG-07)', function (): void {
    Customer::factory()->create();
    $group = DB::table('customers')->value('customer_group_id');
    DB::table('customers')->insert(array_map(fn (int $i): array => [
        'uuid' => 'bulk-'.$i, 'customer_group_id' => $group, 'name' => 'n', 'email' => "bulk{$i}@example.test", 'password' => 'x',
        'email_verified_at' => now(), 'consent_at' => now(), 'created_at' => now(),
    ], range(1, SegmentPreview::SYNC_LIMIT)));
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $preview = app(SegmentPreview::class);
    $key = $preview->start($admin, SegmentConditions::fromArray([['type' => 'consent', 'value' => 'none']]));

    expect($preview->result($admin, $key)['status'])->toBe('pending')
        ->and($preview->result(User::factory()->admin()->create(), $key)['status'])->toBe('expired');

    Queue::assertPushed(CountSegmentPreview::class, function (CountSegmentPreview $job) use ($preview): bool {
        $job->handle($preview, app(MarketingFeatures::class));

        return true;
    });

    expect($preview->result($admin, $key)['count'])->toBe(SegmentPreview::SYNC_LIMIT + 1);
});

it('limits the queued counts of one staff member (SG-07, NF-120)', function (): void {
    $group = Customer::factory()->create()->customer_group_id;
    DB::table('customers')->insert(array_map(fn (int $i): array => [
        'uuid' => 'bulk-'.$i, 'customer_group_id' => $group, 'name' => 'n', 'email' => "bulk{$i}@example.test", 'password' => 'x',
        'email_verified_at' => now(), 'consent_at' => now(), 'created_at' => now(),
    ], range(1, SegmentPreview::SYNC_LIMIT)));
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $preview = app(SegmentPreview::class);
    $conditions = SegmentConditions::fromArray([['type' => 'consent', 'value' => 'none']]);
    $statuses = [];

    foreach (range(1, SegmentPreview::QUEUED_PER_MINUTE + 3) as $click) {
        $statuses[] = $preview->result($admin, $preview->start($admin, $conditions))['status'];
    }

    Queue::assertPushed(CountSegmentPreview::class, SegmentPreview::QUEUED_PER_MINUTE);
    expect(array_count_values($statuses))->toBe(['pending' => SegmentPreview::QUEUED_PER_MINUTE, 'throttled' => 3]);

    // Another staff member has a limit of their own.
    $other = User::factory()->admin()->create();

    expect($preview->result($other, $preview->start($other, $conditions))['status'])->toBe('pending');
});

it('removes rows of former builds in the nightly cleanup (NF-117)', function (): void {
    $customer = Customer::factory()->create();
    $segment = builtSegment([['type' => 'consent', 'value' => 'none']]);
    DB::table('customer_segment_members')->insert(['segment_id' => $segment->id, 'customer_id' => $customer->id, 'build_no' => 99]);

    expect(app(SegmentBuilder::class)->purgeOldBuilds(microtime(true) + 5))->toBe(1)
        ->and(memberIds($segment))->toBe([$customer->id]);
});

it('recalculates the customer when a request is removed for good (SG-06)', function (): void {
    $buyer = Customer::factory()->create();
    completedOrder($buyer, '100.00');
    $gone = completedOrder($buyer, '50.00');
    calculateStats();

    $gone->forceDelete();

    expect(CustomerStat::query()->findOrFail($buyer->id)->orders_count)->toBe(1)
        ->and(CustomerStat::query()->findOrFail($buyer->id)->orders_total)->toBe(10000);
});

it('clears the rows of a build that died while segments are off (SG-06, NF-117)', function (): void {
    // Explicit ids: MySQL does not reuse the numbers of earlier tests, and one step covers the first thousand.
    Customer::factory()->count(3)->sequence(['id' => 1], ['id' => 2], ['id' => 3])->create();
    $segment = CustomerSegment::factory()->create(['conditions' => [['type' => 'consent', 'value' => 'none']]]);
    $builder = app(SegmentBuilder::class);
    Queue::fake();
    $builder->start($segment);
    $builder->step($segment->id, DB::table('customer_segments')->value('build_token'), 0, microtime(true));
    marketingSettings(['segments_enabled' => false, 'mailings_enabled' => false, 'consent_enabled' => false]);

    expect($builder->purgeOldBuilds(microtime(true) + 5))->toBe(0);
    $this->travel(31)->minutes();

    expect($builder->purgeOldBuilds(microtime(true) + 5))->toBe(3)
        ->and($segment->refresh()->build_state)->toBe(SegmentBuildState::Failed)
        ->and(DB::table('customer_segment_members')->count())->toBe(0);
});
