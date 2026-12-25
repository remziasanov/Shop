<?php

declare(strict_types=1);

use App\Enums\CarrierCode;
use App\Enums\OrderStatus;
use App\Enums\PickupPointType;
use App\Enums\SyncRunState;
use App\Jobs\SyncPickupPoints;
use App\Models\DeliveryCity;
use App\Models\DeliveryRequest;
use App\Models\DeliverySyncRun;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PickupPoint;
use App\Services\Delivery\Carriers\CarrierCall;
use App\Services\Delivery\Carriers\CarrierCapabilities;
use App\Services\Delivery\Carriers\CarrierDriver;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\PointData;
use App\Services\Delivery\Carriers\Data\PointsPage;
use App\Services\Delivery\Carriers\FakeCarrierDriver;
use App\Services\Delivery\DeliveryRetention;
use App\Services\Delivery\PickupSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * PP-01…PP-05, PP-10, NF-128, NF-131: the copy of the pickup points and its synchronisation.
 */

/** The test service answering the points with one fixed page. */
function pointsAnswer(array $points): void
{
    $driver = Mockery::mock(CarrierDriver::class);
    $driver->shouldReceive('capabilities')->andReturn(new CarrierCapabilities(quote: true, pickupPoints: true));
    $driver->shouldReceive('credentialFields')->andReturn((new FakeCarrierDriver)->credentialFields());
    $driver->shouldReceive('tokenCall')->andReturn(null);
    $driver->shouldReceive('pointsCall')->andReturn(CarrierCall::local(fn (): PointsPage => new PointsPage($points)));
    app(CarrierManager::class)->extend(CarrierCode::Fake, fn () => $driver);
}

function pointData(string $code, array $with = []): PointData
{
    return new PointData(...($with + ['code' => $code, 'type' => PickupPointType::Office, 'name' => 'Пункт', 'regionCode' => '63', 'city' => 'Самара', 'address' => 'ул. Мира, 1']));
}

it('loads page by page, activates the list after the last one and rebuilds the cities (PP-04, PP-03)', function (): void {
    connectedCarriers();
    $run = syncPoints();

    expect($run->state)->toBe(SyncRunState::Done)
        ->and([$run->loaded, $run->added, $run->updated, $run->deactivated])->toBe([12, 12, 0, 0])
        ->and(PickupPoint::query()->where('is_active', true)->count())->toBe(12)
        ->and(DeliveryCity::query()->orderBy('region_code')->pluck('points_count', 'name')->all())->toBe(['Казань' => 4, 'Самара' => 4, 'Москва' => 4])
        ->and(DeliveryCity::query()->where('name', 'Самара')->sole()->carrier_codes)->toBe(['fake' => 'FC-63']);

    $again = syncPoints();

    expect([$again->added, $again->updated])->toBe([0, 12])->and(PickupPoint::query()->count())->toBe(12);
});

it('continues in the next job without duplicates and keeps the old list until the end', function (): void {
    connectedCarriers();
    $sync = app(PickupSync::class);
    $run = $sync->start(CarrierCode::Fake);

    // No time left: one page per step.
    expect($sync->step($run->id, 0.0))->toBeTrue()
        ->and(PickupPoint::query()->count())->toBe(5)
        ->and(PickupPoint::query()->where('is_active', true)->count())->toBe(0)
        ->and($sync->step($run->id, 0.0))->toBeTrue()
        ->and($sync->step($run->id, 0.0))->toBeFalse()
        ->and(PickupPoint::query()->where('is_active', true)->count())->toBe(12);
});

it('keeps the whole previous list when less than 70% arrived (PP-04)', function (array $points): void {
    connectedCarriers();
    syncPoints();
    pointsAnswer($points);

    $run = syncPoints();

    expect($run->state)->toBe(SyncRunState::Failed)->and($run->error)->not->toBeNull()
        ->and(PickupPoint::query()->where('is_active', true)->count())->toBe(12);
})->with([
    'empty' => [[]],
    'cut' => [array_map(fn (int $i): PointData => pointData('NEW-'.$i), range(1, 8))],
]);

it('stores texts of a service as plain text and skips unusable codes (NF-131)', function (): void {
    connectedCarriers();
    pointsAnswer([
        pointData('A-1', ['name' => '<b>Пункт</b> <script>x()</script>', 'address' => "ул. Мира,\n<i>1</i>", 'lat' => '53.12345678', 'lon' => 'abc']),
        pointData('bad code/..'),
        pointData('A-2', ['regionCode' => '999']),
    ]);

    $run = syncPoints();
    $point = PickupPoint::query()->where('code', 'A-1')->sole();

    expect($point->name)->toBe('Пункт x()')->and($point->address)->toBe('ул. Мира, 1')
        ->and((string) $point->lat)->toStartWith('53.12345')->and($point->lon)->toBeNull()
        ->and(PickupPoint::query()->count())->toBe(2)
        ->and(PickupPoint::query()->where('code', 'A-2')->sole()->region_code)->toBeNull()
        ->and($run->skipped)->toBe(2);
});

it('loads only the chosen regions (PP-01)', function (): void {
    connectedCarriers(['fake_config' => ['regions' => ['63']]]);
    syncPoints();

    expect(PickupPoint::query()->pluck('region_code')->unique()->all())->toBe(['63']);
});

it('fails a run after three failed portions and keeps the staff choice to hide a point', function (): void {
    connectedCarriers();
    syncPoints();
    PickupPoint::query()->where('code', 'SMR-1')->sole()->forceFill(['hidden_by_staff' => true])->save();
    syncPoints();

    expect(PickupPoint::query()->where('code', 'SMR-1')->sole()->hidden_by_staff)->toBeTrue();

    config(['shop.fake_carrier' => ['points' => 'server']]);
    $sync = app(PickupSync::class);
    $run = $sync->start(CarrierCode::Fake);

    foreach (range(1, 3) as $attempt) {
        SyncPickupPoints::dispatchSync($run->id);
    }

    expect($run->refresh()->state)->toBe(SyncRunState::Failed)->and($run->attempts)->toBe(3);
});

it('counts any other error as an attempt and fails the run after three (PP-04)', function (): void {
    connectedCarriers();
    $driver = Mockery::mock(CarrierDriver::class);
    $driver->shouldReceive('capabilities')->andReturn(new CarrierCapabilities(quote: true, pickupPoints: true));
    $driver->shouldReceive('credentialFields')->andReturn((new FakeCarrierDriver)->credentialFields());
    $driver->shouldReceive('tokenCall')->andReturn(null);
    $driver->shouldReceive('pointsCall')->andThrow(new RuntimeException('broken driver'));
    app(CarrierManager::class)->extend(CarrierCode::Fake, fn () => $driver);
    $run = app(PickupSync::class)->start(CarrierCode::Fake);

    SyncPickupPoints::dispatchSync($run->id);
    expect($run->refresh()->state)->toBe(SyncRunState::Running)->and($run->attempts)->toBe(1)->and($run->error)->toBe('RuntimeException');

    SyncPickupPoints::dispatchSync($run->id);
    SyncPickupPoints::dispatchSync($run->id);

    expect($run->refresh()->state)->toBe(SyncRunState::Failed)->and($run->attempts)->toBe(3);
});

it('starts no page it could not finish inside the job (NF-128)', function (): void {
    connectedCarriers();
    $sync = app(PickupSync::class);
    $run = $sync->start(CarrierCode::Fake);

    // Less than a page's time limit and margin left after the first page: the next job takes over.
    expect($sync->step($run->id, microtime(true) + 11))->toBeTrue()
        ->and(PickupPoint::query()->count())->toBe(FakeCarrierDriver::PAGE_SIZE);
});

it('marks the orders whose point closed, once, and leaves their status (PP-10)', function (): void {
    connectedCarriers();
    syncPoints();
    $point = PickupPoint::query()->where('code', 'SMR-4')->sole();
    $make = function (OrderStatus $status) use ($point): OrderDelivery {
        $order = Order::factory()->create();
        $order->forceFill(['status' => $status])->save();

        return OrderDelivery::factory()->create(['order_id' => $order->id, 'pickup_point_id' => $point->id]);
    };
    $new = $make(OrderStatus::New);
    $done = $make(OrderStatus::Completed);
    pointsAnswer(PickupPoint::query()->where('code', '!=', 'SMR-4')->get()->map(fn (PickupPoint $p): PointData => pointData($p->code))->all());

    syncPoints();

    expect($point->refresh()->is_active)->toBeFalse()
        ->and($new->refresh()->pickup_point_gone_at)->not->toBeNull()
        ->and($done->refresh()->pickup_point_gone_at)->toBeNull()
        ->and($new->order->refresh()->status)->toBe(OrderStatus::New);
});

it('queues one job per service at night, continues a lost run and reads nothing while off (NF-128)', function (): void {
    Queue::fake();
    DB::enableQueryLog();
    Artisan::call('shop:delivery --sync-points');
    Artisan::call('shop:delivery');

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => str_contains($q, 'delivery_') || str_contains($q, 'pickup_')))->toBe([]);
    Queue::assertNothingPushed();

    connectedCarriers();
    Artisan::call('shop:delivery --sync-points');
    Queue::assertPushed(SyncPickupPoints::class, 1);

    Artisan::call('shop:delivery');
    Queue::assertPushed(SyncPickupPoints::class, 1);

    $this->travel(6)->minutes();
    Artisan::call('shop:delivery');
    Queue::assertPushed(SyncPickupPoints::class, 2);
    expect(DeliverySyncRun::query()->count())->toBe(1);
});

it('cleans the journal and gone points after 30 days and keeps 20 reports (NF-128)', function (): void {
    DeliveryRequest::factory()->create(['created_at' => now()->subDays(31)]);
    DeliveryRequest::factory()->create();
    $gone = PickupPoint::factory()->create();
    $gone->forceFill(['is_active' => false, 'updated_at' => now()->subDays(31)])->save();
    PickupPoint::factory()->create();

    foreach (range(1, 23) as $number) {
        DeliverySyncRun::factory()->create(['carrier' => CarrierCode::Fake, 'sync_no' => $number]);
    }

    DeliverySyncRun::query()->update(['state' => SyncRunState::Done->value]);

    app(DeliveryRetention::class)->purge(microtime(true) + 10);

    expect(DeliveryRequest::query()->count())->toBe(1)
        ->and(PickupPoint::query()->count())->toBe(1)
        ->and(DeliverySyncRun::query()->count())->toBe(20);
});
