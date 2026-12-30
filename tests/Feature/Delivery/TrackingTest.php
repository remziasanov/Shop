<?php

declare(strict_types=1);

use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use App\Enums\TelegramMessageKind;
use App\Enums\TelegramMessageStatus;
use App\Jobs\PollShipments;
use App\Jobs\SendCustomerTelegramMessage;
use App\Jobs\SendShipmentMail;
use App\Mail\ShipmentStatusMail;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Delivery\Shipments\ShipmentHistory;
use App\Services\Delivery\Shipments\ShipmentTracker;
use App\Services\Orders\OrderService;
use App\Settings\OrderDeskSettings;
use App\Settings\TelegramSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/* TK-01…TK-12 with the test service: accepted after 1 h, in transit after 1 day, arrived after 3, delivered after 4. */

beforeEach(function (): void {
    $this->withoutVite();
    Mail::fake();
    resetFormGuard();
    Carbon::setTestNow('2027-02-01 10:00:00');
});

function poll(): void
{
    test()->artisan('shop:delivery')->assertSuccessful();
}

function trackRequests(): int
{
    return DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Track->value)->count();
}

/** A registered shipment of a confirmed courier order. */
function sentOrder(array $settings = []): array
{
    shipmentShop($settings);
    $order = courierOrder();
    $shipment = createShipment($order);

    return [$order->refresh(), $shipment];
}

it('asks the due shipments only, stores each event once and never moves back (TK-04)', function (): void {
    [$order, $shipment] = sentOrder();
    poll();
    expect(trackRequests())->toBe(0);

    $this->travel(2)->hours();
    poll();
    expect(trackRequests())->toBe(1)->and($shipment->refresh()->delivery_state)->toBe(DeliveryState::Accepted)
        ->and($shipment->events()->count())->toBe(2)->and($shipment->next_check_at->format('H:i'))->toBe('16:00');

    PollShipments::dispatchSync('fake', [$shipment->id]);
    expect($shipment->events()->count())->toBe(2)
        // Automatic status changes are off by default (TK-07).
        ->and($order->refresh()->status)->toBe(OrderStatus::Confirmed);
});

it('backs off after failures and gives up after twenty with a problem (TK-04, TK-05)', function (): void {
    [, $shipment] = sentOrder();
    config()->set('shop.fake_carrier', ['track' => 'server']);
    $this->travel(20)->minutes();
    poll();
    expect($shipment->refresh()->getAttribute('check_failures'))->toBe(1)->and($shipment->next_check_at->diffInMinutes(now(), true))->toBeBetween(29, 31);

    Shipment::query()->whereKey($shipment->id)->update(['check_failures' => 19, 'next_check_at' => now()]);
    poll();
    expect($shipment->refresh()->tracking_stopped_at)->not->toBeNull()->and($shipment->problem)->toBe(ShipmentProblem::Unreachable);

    config()->set('shop.fake_carrier', []);
    app(ShipmentTracker::class)->checkNow($shipment, User::factory()->admin()->create());
    expect($shipment->refresh()->tracking_stopped_at)->toBeNull()->and($shipment->problem)->toBeNull();
});

it('stops a shipment that is too long on the way (TK-05)', function (): void {
    [, $shipment] = sentOrder(['track_max_days' => 14]);
    $this->travel(15)->days();
    poll();

    expect($shipment->refresh()->problem)->toBe(ShipmentProblem::Stale)->and($shipment->tracking_stopped_at)->not->toBeNull()
        ->and(trackRequests())->toBe(0);
});

it('tells the buyer once that the parcel waits, and holds the notice for the night (TK-10)', function (): void {
    [$order, $shipment] = sentOrder();
    Order::query()->whereKey($order->id)->update(['customer_id' => Customer::factory()->create()->id]);
    // Arrived 72 hours after 10:00: at 23:00 of that day.
    Carbon::setTestNow('2027-02-04 23:00:00');
    Queue::fake([SendShipmentMail::class]);
    poll();
    expect($shipment->refresh()->delivery_state)->toBe(DeliveryState::Arrived)->and($shipment->getAttribute('arrived_notified_at'))->toBeNull();
    Queue::assertNothingPushed();

    Carbon::setTestNow('2027-02-05 08:10:00');
    poll();
    poll();
    Queue::assertPushed(SendShipmentMail::class, 1);
    expect(CustomerNotification::query()->where('type', 'shipment_arrived')->count())->toBe(1);
    expect((new ShipmentStatusMail($order->refresh(), true))->render())->toContain('ждёт');
});

it('sends no late notice and keeps the history to unified names (TK-06, TK-10)', function (): void {
    [$order] = sentOrder();
    $this->travel(5)->days();
    Queue::fake([SendShipmentMail::class]);
    poll();
    Queue::assertNothingPushed();

    $block = app(ShipmentHistory::class)->block($order->refresh());
    expect($block['state'])->toBe(DeliveryState::Delivered->label())->and($block['events'])->toHaveCount(5);

    deliverySettings(['tracking_enabled' => false]);
    expect(app(ShipmentHistory::class)->block($order))->toBeNull();
});

it('moves the status forward only, by events after the switch and after a manual change (TK-07, TK-08)', function (): void {
    [$order, $shipment] = sentOrder();
    $this->travel(2)->hours();
    poll();
    // Switched on after the event: it does not count.
    $this->travel(1)->minutes();
    deliverySettings(['auto_shipped' => true, 'auto_shipped_since' => now()->toIso8601String()]);
    poll();
    expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);

    $this->travel(1)->days();
    Shipment::query()->whereKey($shipment->id)->update(['next_check_at' => now()]);
    poll();
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped);
    $entry = OrderStatusHistory::query()->where('order_id', $order->id)->latest('id')->first();
    expect($entry->source->value)->toBe('delivery')->and($entry->user_id)->toBeNull()->and($entry->comment)->toContain('Служба доставки');
});

it('completes a delivered order after the delay and only when paid (TK-09)', function (): void {
    [$order] = sentOrder(['auto_completed' => true, 'auto_completed_since' => '2027-01-01T00:00:00+00:00']);
    $desk = app(OrderDeskSettings::class);
    $desk->payments_enabled = true;
    $desk->save();
    app(OrderService::class)->changeStatus($order, OrderStatus::Shipped, User::factory()->admin()->create(), quiet: true);
    $this->travel(4)->days();
    $this->travel(1)->hours();
    poll();
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped);

    $this->travel(2)->days();
    poll();
    // Delay passed, not paid.
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped);

    Order::query()->whereKey($order->id)->update(['payment_status' => PaymentStatus::Paid->value]);
    poll();
    expect($order->refresh()->status)->toBe(OrderStatus::Completed)->and($order->completed_at)->not->toBeNull();
});

it('follows numbers typed by hand only when asked to (TK-01)', function (): void {
    shipmentShop();
    $order = courierOrder();
    Order::query()->whereKey($order->id)->update(['shipping_carrier' => 'fake', 'tracking_number' => 'HAND0001']);
    poll();
    expect(Shipment::query()->count())->toBe(0);

    deliverySettings(['track_manual' => true]);
    poll();
    $shipment = Shipment::query()->sole();
    expect($shipment->is_manual)->toBeTrue()->and($shipment->state)->toBe(ShipmentState::Registered);
});

it('makes no query and no request while tracking and shipments are off (NF-129)', function (): void {
    $this->artisan('shop:delivery');
    DB::enableQueryLog();
    $this->artisan('shop:delivery')->assertSuccessful();

    expect(array_filter(DB::getQueryLog(), fn (array $q): bool => ! str_contains($q['query'], 'settings')))->toBe([]);
});

it('adds at most two queries to the order card of the cabinet (NF-129)', function (): void {
    [$order] = sentOrder();
    $this->travel(2)->hours();
    poll();
    DB::enableQueryLog();
    app(ShipmentHistory::class)->block($order->refresh());
    $own = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'shipment'));

    expect($own)->toHaveCount(2);
});

it('keeps an unknown code as it is, shows it to nobody and still reads the state (TK-03)', function (): void {
    [$order, $shipment] = sentOrder();
    config()->set('shop.fake_carrier', ['track' => 'unknown_code']);
    $this->travel(2)->hours();
    poll();

    expect($shipment->refresh()->delivery_state)->toBe(DeliveryState::Accepted)->and($shipment->events()->where('code', 'ZZ_99')->value('delivery_state'))->toBe(DeliveryState::Unknown);
    $block = app(ShipmentHistory::class)->block($order->refresh());
    expect(array_column($block['events'], 'label'))->not->toContain(DeliveryState::Unknown->label());

    // TK-03: counted in the request journal of the call, which also says what it was about (DL-14).
    $row = DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Track->value)->sole();
    expect($row->unknown_codes)->toBe(1)->and($row->order_id)->toBe($order->id)->and($row->shipment_id)->toBe($shipment->id)
        ->and(DeliveryRequest::query()->where('operation', '!=', DeliveryRequestOperation::Track->value)->sum('unknown_codes'))->toEqual(0);
});

it('keeps following the state when the events are full (TK-02)', function (): void {
    [, $shipment] = sentOrder();
    foreach (range(1, ShipmentTracker::MAX_EVENTS) as $i) {
        ShipmentEvent::query()->create(['shipment_id' => $shipment->id, 'delivery_state' => DeliveryState::Created, 'code' => 'X'.$i, 'happened_at' => now()]);
    }
    $this->travel(5)->days();
    poll();

    expect($shipment->refresh()->delivery_state)->toBe(DeliveryState::Delivered)->and($shipment->events()->count())->toBe(ShipmentTracker::MAX_EVENTS);
});

it('stops a week after the order was completed or cancelled (TK-05)', function (OrderStatus $to): void {
    [$order, $shipment] = sentOrder();
    $admin = User::factory()->admin()->create();
    $orders = app(OrderService::class);

    if ($to === OrderStatus::Completed) {
        $orders->changeStatus($order, OrderStatus::Shipped, $admin, quiet: true);
    }

    $orders->changeStatus($order, $to, $admin, quiet: true);
    $this->travel(8)->days();
    poll();

    expect($shipment->refresh()->tracking_stopped_at)->not->toBeNull()->and(trackRequests())->toBe(0);
})->with([OrderStatus::Completed, OrderStatus::Cancelled]);

it('never moves an order out of another status, nor one touched meanwhile (TK-07, TK-08)', function (OrderStatus $from): void {
    [$order] = sentOrder(['auto_shipped' => true, 'auto_shipped_since' => '2027-01-01T00:00:00+00:00']);
    Order::query()->whereKey($order->id)->update(['status' => $from->value]);
    $this->travel(2)->hours();
    poll();

    expect($order->refresh()->status)->toBe($from);
})->with([OrderStatus::New, OrderStatus::Ready, OrderStatus::Cancelled, OrderStatus::Completed]);

it('gives way to a change made while it decided (TK-07)', function (): void {
    [$order] = sentOrder();
    $stale = Order::query()->findOrFail($order->id);
    Order::query()->whereKey($order->id)->update(['version' => $order->version + 1]);

    expect(app(OrderService::class)->advanceByDelivery($stale, OrderStatus::Shipped, 'test'))->toBeFalse()
        ->and($order->refresh()->status)->toBe(OrderStatus::Confirmed);
});

it('writes no Telegram message after /stop, only the reason (TK-10, TN-05)', function (): void {
    [$order] = sentOrder();
    connectTelegramBot();
    $telegram = app(TelegramSettings::class);
    $telegram->customer_notifications_enabled = true;
    $telegram->save();
    $customer = Customer::factory()->create();
    $account = TelegramAccount::factory()->chatStarted()->create(['notify_enabled' => false]);
    $account->forceFill(['customer_id' => $customer->id])->save();
    Order::query()->whereKey($order->id)->update(['customer_id' => $customer->id, 'telegram_account_id' => $account->id]);
    Carbon::setTestNow('2027-02-04 11:00:00');
    Queue::fake([SendCustomerTelegramMessage::class]);
    poll();

    Queue::assertNothingPushed();
    expect(TelegramMessage::query()->where('kind', TelegramMessageKind::ShipmentArrived->value)->value('status'))->toBe(TelegramMessageStatus::Skipped);
});
