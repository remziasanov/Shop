<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Jobs\AssignOrderManagers;
use App\Jobs\BackfillOrderItemCosts;
use App\Jobs\RecalculateReportDays;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReportDailyProduct;
use App\Models\ReportDailySale;
use App\Models\ReportDay;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Settings\OrderDeskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-15 12:00:00', config('app.timezone')));
});

function dirtyDays(): array
{
    return ReportDay::query()->whereNotNull('dirty_at')->orderBy('day')->get()->pluck('day')->all();
}

it('marks nothing and does nothing while the reports are off (RP-01, RP-07)', function (): void {
    $order = reportSale();
    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, editAdmin());
    app(OrderService::class)->delete($order, editAdmin());

    $this->artisan('shop:reports')->assertSuccessful();
    $this->artisan('shop:reports --refresh=35')->assertSuccessful();
    $this->artisan('shop:reports --rebuild')->assertSuccessful();
    (new RecalculateReportDays)->handle(app(SalesReportBuilder::class), app(ReportDirtyDays::class));

    expect(app(OrderDeskSettings::class)->reports_enabled)->toBeFalse()
        ->and(ReportDay::query()->count())->toBe(0)
        ->and(ReportDailySale::query()->count())->toBe(0);
});

it('follows a status change, a deletion and a restore (RP-07)', function (): void {
    reportSettings();
    $order = reportSale(at: '2026-03-10 10:00:00');
    rebuildDay();
    expect(dayTotals()['orders'])->toBe(1)->and(dirtyDays())->toBe([]);

    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, editAdmin());
    expect(dirtyDays())->toBe(['2026-03-10']);
    $this->artisan('shop:reports')->assertSuccessful();
    expect(dayTotals()['orders'])->toBe(0)->and(dirtyDays())->toBe([]);

    $other = reportSale(at: '2026-03-10 11:00:00');
    app(OrderService::class)->delete($other, editAdmin());
    expect(dirtyDays())->toBe(['2026-03-10']);
    rebuildDay();
    expect(dayTotals()['orders'])->toBe(0);

    Order::withTrashed()->findOrFail($other->id)->restore();
    expect(dirtyDays())->toBe(['2026-03-10']);
});

it('changes the products of the day after an edit of the positions (RP-07)', function (): void {
    reportSettings();
    $product = Product::factory()->create(['base_price' => '100.00', 'stock_qty' => null]);
    $order = editableOrder([[$product, 1]], attributes: ['created_at' => '2026-03-10 10:00:00']);
    rebuildDay();
    expect((int) ReportDailyProduct::query()->sum('qty'))->toBe(1);

    saveEdit($order, withQty($order, $product, 3));
    expect(dirtyDays())->toBe(['2026-03-10']);
    $this->artisan('shop:reports')->assertSuccessful();

    expect((int) ReportDailyProduct::query()->sum('qty'))->toBe(3)
        ->and(dayTotals()['goods'])->toBe(30000);
});

it('gives the same rows when run again (RP-07)', function (): void {
    reportSettings();
    reportSale();
    reportSale([['10.00', 2]]);
    rebuildDay();
    $first = DB::table('report_daily_sales')->orderBy('dimension')->orderBy('dim_key')->get()->map(fn ($row) => collect((array) $row)->except('id')->all())->all();
    rebuildDay();
    $second = DB::table('report_daily_sales')->orderBy('dimension')->orderBy('dim_key')->get()->map(fn ($row) => collect((array) $row)->except('id')->all())->all();

    expect($second)->toBe($first);
});

it('keeps a day dirty that changes while it is being calculated (RP-07)', function (): void {
    reportSettings();
    $order = reportSale();
    app(ReportDirtyDays::class)->mark('2026-03-10');
    $changed = false;

    DB::listen(function (QueryExecuted $query) use ($order, &$changed): void {
        if (! $changed && str_contains($query->sql, 'order_items')) {
            $changed = true;
            // Even a mark within the same second as the one that was read survives.
            app(ReportDirtyDays::class)->markOrder($order);
        }
    });

    rebuildDay();

    expect($changed)->toBeTrue()->and(dirtyDays())->toBe(['2026-03-10']);
});

it('works newest first within its budget and queues a continuation (RP-07, NF-83)', function (): void {
    reportSettings();

    foreach (['2026-03-10', '2026-03-11', '2026-03-12'] as $day) {
        app(ReportDirtyDays::class)->mark($day);
    }

    Queue::fake();
    (new RecalculateReportDays(0.0))->handle(app(SalesReportBuilder::class), app(ReportDirtyDays::class));

    expect(dirtyDays())->toBe(['2026-03-10', '2026-03-11']);
    Queue::assertPushed(RecalculateReportDays::class, 1);
});

it('finishes the chain and stays out of the way of a running job (RP-07)', function (): void {
    reportSettings();

    foreach (['2026-03-10', '2026-03-11', '2026-03-12'] as $day) {
        app(ReportDirtyDays::class)->mark($day);
    }

    $lock = Cache::lock('reports:recalculate', 60);
    $lock->get();
    RecalculateReportDays::dispatchSync(0.0);
    expect(dirtyDays())->toHaveCount(3);

    $lock->release();
    RecalculateReportDays::dispatch(0.0);
    expect(dirtyDays())->toBe([]);
});

it('is unique and stays under the job limit (NF-83)', function (): void {
    $job = new RecalculateReportDays;

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->timeout)->toBeLessThanOrEqual(40)
        ->and($job->budget)->toBeLessThanOrEqual(25.0);
});

it('rebuilds every day from the first request and reports the progress (RP-08)', function (): void {
    reportSale(at: '2026-03-01 10:00:00');
    reportSettings();
    Queue::fake();

    app(ReportDirtyDays::class)->rebuild();
    $state = app(SalesReportQuery::class)->state(ReportPeriod::make('custom', '2026-03-01', '2026-03-15'));

    expect($state['total'])->toBe(15)
        ->and($state['pending'])->toBe(15)
        ->and($state['incomplete'])->toBeTrue()
        ->and(app(OrderDeskSettings::class)->reports_timezone)->toBe(config('app.timezone'));
    Queue::assertPushed(RecalculateReportDays::class);

    (new RecalculateReportDays)->handle(app(SalesReportBuilder::class), app(ReportDirtyDays::class));
    $state = app(SalesReportQuery::class)->state(ReportPeriod::make('custom', '2026-03-01', '2026-03-15'));

    expect($state['pending'])->toBe(0)
        ->and($state['incomplete'])->toBeFalse()
        ->and($state['computed_at'])->not->toBeNull()
        ->and(dayTotals('2026-03-01')['orders'])->toBe(1);
});

it('queues only when days are dirty and re-marks the last 35 days at night (NF-83)', function (): void {
    reportSettings();
    Queue::fake();

    $this->artisan('shop:reports')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->artisan('shop:reports --refresh=35')->assertSuccessful();
    Queue::assertNothingPushed();
    expect(dirtyDays())->toHaveCount(35)
        ->and(dirtyDays()[0])->toBe('2026-02-09')
        ->and(dirtyDays()[34])->toBe('2026-03-15');

    $this->artisan('shop:reports')->assertSuccessful();
    Queue::assertPushed(RecalculateReportDays::class, 1);
});

it('fills empty cost snapshots with today’s purchase prices on request (RP-05)', function (): void {
    reportSettings();
    $product = Product::factory()->create(['cost_price' => '40.00']);
    $variant = ProductVariant::factory()->create(['cost_price' => '55.00']);
    $plain = Product::factory()->create(['cost_price' => null]);
    $order = Order::factory()->create(['created_at' => '2026-03-10 10:00:00']);
    $a = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id]);
    $b = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $variant->product_id, 'variant_id' => $variant->id]);
    $c = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $plain->id]);
    $d = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'cost_price' => '1.00']);
    Queue::fake([RecalculateReportDays::class]);

    BackfillOrderItemCosts::dispatchSync();

    expect($a->refresh()->cost_price)->toBe('40.00')
        ->and($b->refresh()->cost_price)->toBe('55.00')
        ->and($c->refresh()->cost_price)->toBeNull()
        ->and($d->refresh()->cost_price)->toBe('1.00')
        ->and(dirtyDays())->toContain('2026-03-10');
    Queue::assertPushed(RecalculateReportDays::class);
});

it('assigns the staff member of the earliest history entry to requests without one (RP-12)', function (): void {
    reportSettings();
    $first = editAdmin();
    $second = editAdmin();
    $order = Order::factory()->create();
    $kept = Order::factory()->create();
    $kept->forceFill(['manager_id' => $second->id])->save();
    $none = Order::factory()->create(['type' => OrderType::Order]);

    foreach ([[$order, null], [$order, $first], [$order, $second], [$kept, $first], [$none, null]] as [$target, $user]) {
        OrderStatusHistory::factory()->create(['order_id' => $target->id, 'user_id' => $user?->id]);
    }

    Queue::fake([RecalculateReportDays::class]);
    $this->artisan('shop:reports --assign-managers')->assertSuccessful();

    expect($order->refresh()->manager_id)->toBe($first->id)
        ->and($kept->refresh()->manager_id)->toBe($second->id)
        ->and($none->refresh()->manager_id)->toBeNull();
    Queue::assertPushed(RecalculateReportDays::class);
});

it('continues a backfill in the next job when the time is over (NF-83)', function (): void {
    reportSettings();
    $order = Order::factory()->create();
    OrderItem::factory()->count(BackfillOrderItemCosts::BATCH + 1)->create(['order_id' => $order->id]);
    Queue::fake();

    (new BackfillOrderItemCosts(0, 0.0))->handle(app(ReportDirtyDays::class));
    Queue::assertPushed(BackfillOrderItemCosts::class, 1);
    (new AssignOrderManagers(0, 0.0))->handle(app(ReportDirtyDays::class));
    Queue::assertPushed(AssignOrderManagers::class, 1);
});
