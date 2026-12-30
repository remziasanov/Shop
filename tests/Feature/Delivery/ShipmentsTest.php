<?php

declare(strict_types=1);

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryRequestOperation;
use App\Enums\OrderStatus;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use App\Exceptions\SalesException;
use App\Exceptions\ShipmentException;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Jobs\FetchShipmentLabel;
use App\Jobs\RegisterShipment;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\DeliveryRequest;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderDelivery;
use App\Models\PickupPoint;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Delivery\CarrierConnection;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryRetention;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Shipments\ShipmentLabels;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Delivery\Shipments\ShipmentTracker;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Settings\DeliverySettings;
use App\Support\AtomicRateLimiter;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/* SH-01…SH-13, DL-13, NF-127, NF-130, NF-133 with the test service only. */

beforeEach(function (): void {
    $this->withoutVite();
    Storage::fake('local');
    resetFormGuard();
});

function createRequests(): int
{
    return DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Create->value)->count();
}

it('is absent until the services, the tracking number and the policy allow it (SH-01)', function (): void {
    shipmentShop(['shipments_enabled' => false, 'tracking_enabled' => false]);
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $this->actingAs($admin);

    expect(app(DeliveryFeatures::class)->shipments())->toBeFalse();
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertActionHidden('create_shipment');
    $this->get(ShipmentResource::getUrl())->assertForbidden();

    deliverySettings(['shipments_enabled' => true, 'policy_updated' => false]);
    expect(app(DeliveryFeatures::class)->shipments())->toBeFalse();

    deliverySettings(['policy_updated' => true]);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertActionVisible('create_shipment');
    $this->get(ShipmentResource::getUrl())->assertOk();
});

it('registers in the background once, writes the number to the order and keeps the status (SH-05, SH-06)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $version = $order->version;
    $this->actingAs($admin);

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->callAction('create_shipment', ['declared_value' => '1000', 'cod' => '0'])
        ->assertHasNoActionErrors();

    $shipment = Shipment::query()->sole();
    expect($shipment->state)->toBe(ShipmentState::Registered)->and($shipment->tracking_number)->toStartWith('FAKE')
        ->and(createRequests())->toBe(1);
    $order->refresh();
    expect($order->tracking_number)->toBe($shipment->tracking_number)->and($order->shipping_carrier)->toBe('fake')
        ->and($order->status)->toBe(OrderStatus::Confirmed)->and($order->version)->toBeGreaterThan($version)
        ->and(OrderChange::query()->where('order_id', $order->id)->where('field', 'tracking_number')->count())->toBe(1)
        ->and(AdminAuditEntry::query()->where('action', 'shipment.registered')->count())->toBe(1);

    // A second run of the job asks nothing; a second shipment is refused.
    RegisterShipment::dispatchSync($shipment->id);
    expect(createRequests())->toBe(1)
        ->and(fn () => createShipment($order, $admin))->toThrow(ShipmentException::class)
        ->and(Shipment::query()->count())->toBe(1);

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertSee($shipment->tracking_number);
    Livewire::test(ListShipments::class)->assertCanSeeTableRecords([$shipment]);
});

it('keeps the number off the order on the test contour (SH-11)', function (): void {
    shipmentShop(config: ['environment' => 'test']);
    $order = courierOrder();
    $shipment = createShipment($order);

    expect($shipment->state)->toBe(ShipmentState::Registered)->and($order->refresh()->tracking_number)->toBeNull();
});

it('checks the data before any service is asked (SH-04)', function (array $changes, string $field, Closure $prepare): void {
    shipmentShop();
    $order = courierOrder();
    $prepare($order);
    DeliveryRequest::query()->delete();

    try {
        createShipment($order, changes: $changes);
        $this->fail('Accepted.');
    } catch (ShipmentException $e) {
        expect($e->errors)->toHaveKey($field);
    }

    expect(Shipment::query()->count())->toBe(0)->and(createRequests())->toBe(0);
})->with([
    'no weight' => [['weightG' => null], 'weight', fn () => null],
    'too heavy' => [['weightG' => 40_000], 'weight', fn () => null],
    'value over the total' => [['declaredValue' => 99_000_000], 'declared_value', fn () => null],
    'cod while switched off' => [['codAmount' => 100], 'cod', fn () => null],
    'bad phone' => [[], 'recipient', fn (Order $o) => Order::query()->whereKey($o->id)->update(['customer_phone' => '123'])],
    'no address' => [[], 'recipient', fn (Order $o) => Order::query()->whereKey($o->id)->update(['delivery_address' => null])],
    'cancelled' => [[], 'carrier', fn (Order $o) => Order::query()->whereKey($o->id)->update(['status' => 'cancelled'])],
    'no point' => [['service' => CarrierService::Pickup], 'pickup_point', fn () => null],
]);

it('needs the right to create, and the payment right to change the cash on delivery (NF-127, SH-07)', function (): void {
    shipmentShop(config: ['cod' => true]);
    $order = courierOrder();

    expect(fn () => createShipment($order, staffWith(['orders.view', 'shipments.view'])))->toThrow(AuthorizationException::class)
        ->and(fn () => createShipment($order, staffWith(['orders.view', 'shipments.view', 'shipments.create']), ['codAmount' => 100]))->toThrow(ShipmentException::class);

    $rest = app(ShipmentService::class)->defaultCod($order);
    expect($rest)->toBeGreaterThan(0);
    $shipment = createShipment($order, staffWith(['orders.view', 'shipments.view', 'shipments.create']), ['codAmount' => $rest]);
    expect($shipment->cod_amount)->toBe(number_format(intdiv($rest, 100), 0, '', '').'.'.str_pad((string) ($rest % 100), 2, '0', STR_PAD_LEFT));
});

it('tells the outcomes of the hand-over apart and never repeats an unknown one (SH-05)', function (string $failure, ShipmentState $state): void {
    shipmentShop();
    $order = courierOrder();
    config()->set('shop.fake_carrier', ['create' => $failure]);
    $shipment = createShipment($order);

    expect($shipment->state)->toBe($state)->and($order->refresh()->tracking_number)->toBeNull();

    if ($state === ShipmentState::Failed) {
        config()->set('shop.fake_carrier', []);
        expect(createShipment($order)->state)->toBe(ShipmentState::Registered);
    } else {
        expect(fn () => createShipment($order))->toThrow(ShipmentException::class);
        config()->set('shop.fake_carrier', []);
        $admin = User::factory()->admin()->create();
        expect(app(ShipmentService::class)->resolve($shipment, $admin))->toBe(ShipmentState::Registered)
            ->and($order->refresh()->tracking_number)->not->toBeNull();
    }
})->with([
    'refusal' => ['refusal', ShipmentState::Failed],
    'time-out' => ['timeout', ShipmentState::Unknown],
    '5xx' => ['server', ShipmentState::Unknown],
]);

it('does not count a token failure as sent and follows a job that died', function (): void {
    shipmentShop();
    $order = courierOrder();
    Cache::flush();
    app(CarrierConnection::class)->check(CarrierCode::Fake, 1);
    Cache::flush();
    config()->set('shop.fake_carrier', ['token' => 'auth']);
    expect(createShipment($order)->state)->toBe(ShipmentState::Failed);

    config()->set('shop.fake_carrier', []);
    Queue::fake([RegisterShipment::class]);
    $shipment = createShipment($order);
    Shipment::query()->whereKey($shipment->id)->update(['requested_at' => now()->subHour()]);
    (new RegisterShipment($shipment->id))->failed(null);
    expect($shipment->refresh()->state)->toBe(ShipmentState::Unknown);
});

it('keeps the label private: a PDF for the right holder, gone after 30 days (SH-08)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    FetchShipmentLabel::dispatchSync($shipment->id);
    $path = $shipment->refresh()->getAttribute('label_path');

    Storage::disk('local')->assertExists($path);
    $this->actingAs(staffWith(['dashboard.view', 'orders.view']))->get(route('admin.shipments.label', $shipment))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.shipments.label', $shipment))->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=label-'.$shipment->uuid.'.pdf');

    $this->travel(31)->days();
    app(DeliveryRetention::class)->purge(microtime(true) + 20);
    Storage::disk('local')->assertMissing($path);
    expect($shipment->refresh()->getAttribute('label_path'))->toBeNull();
});

it('cancels at the service, erases the number, and a cancelled order can take the parcel back (SH-09)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    createShipment($order, $admin);
    $this->actingAs($admin);

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->callAction('shipment_cancel');
    expect(Shipment::query()->sole()->state)->toBe(ShipmentState::Cancelled)->and($order->refresh()->tracking_number)->toBeNull();

    createShipment($order, $admin);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->callAction('change_status', ['status' => OrderStatus::Cancelled->value, 'cancel_shipment' => true]);
    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(Shipment::query()->latest('id')->first()->state)->toBe(ShipmentState::Cancelled);
});

it('locks the method and the place of the order while a shipment is under way (DL-13)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    Order::query()->whereKey($order->id)->update(['status' => 'ready']);
    createShipment($order->refresh(), $admin);
    $order->refresh()->load('items');
    $edit = fn (string $address) => app(OrderEditor::class)->apply($order->id, (int) $order->version, new EditData(
        items: $order->items->map(fn ($i) => new EditItem($i->id, $i->product_id, $i->variant_id, $i->qty, null))->all(),
        customerName: $order->customer_name, customerPhone: $order->customer_phone, customerEmail: $order->customer_email,
        deliveryMethod: $order->delivery_method, deliveryAddress: $address, deliveryPrice: 0, manualDiscount: 0,
        customerComment: $order->customer_comment,
    ), $admin);

    expect(fn () => $edit('ул. Другая, 2'))->toThrow(SalesException::class, __('shipments.errors.locked'));
});

it('forgets the parcel of an anonymized customer (NF-133)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $customer = Customer::factory()->create();
    $order = courierOrder($admin);
    Order::query()->whereKey($order->id)->update(['customer_id' => $customer->id]);
    $shipment = createShipment($order->refresh(), $admin);
    FetchShipmentLabel::dispatchSync($shipment->id);
    $path = $shipment->refresh()->getAttribute('label_path');

    app(CustomerAnonymizer::class)->anonymize($customer, $admin, 'admin');

    $shipment->refresh();
    expect($shipment->tracking_number)->toBeNull()->and($shipment->carrier_ref)->toBeNull()->and($shipment->tracking_stopped_at)->not->toBeNull();
    Storage::disk('local')->assertMissing($path);
    expect($shipment->pickup_point_code)->toBeNull();

    // Nothing brings it back: the action is gone, a waiting job stores nothing, the poll skips the order.
    expect(app(ShipmentLabels::class)->supported($shipment))->toBeFalse();
    FetchShipmentLabel::dispatchSync($shipment->id);
    Storage::disk('local')->assertMissing($path);
    $this->actingAs($admin);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->assertActionHidden('shipment_label_get')->assertActionHidden('shipment_check')->assertActionHidden('shipment_cancel')
        ->assertActionHidden('create_shipment');
    Shipment::query()->whereKey($shipment->id)->update(['tracking_stopped_at' => null, 'next_check_at' => now()]);
    $this->travel(2)->hours();
    $this->artisan('shop:delivery')->assertSuccessful();
    expect($shipment->refresh()->events()->count())->toBe(0)->and($shipment->tracking_number)->toBeNull();
});

it('writes nothing back for an unknown outcome of an anonymized order, nor in a job already running (NF-133)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $customer = Customer::factory()->create();
    $order = courierOrder($admin);
    Order::query()->whereKey($order->id)->update(['customer_id' => $customer->id]);
    config()->set('shop.fake_carrier', ['create' => 'timeout']);
    $shipment = createShipment($order->refresh(), $admin);
    config()->set('shop.fake_carrier', []);
    app(CustomerAnonymizer::class)->anonymize($customer, $admin, 'admin');

    expect(fn () => app(ShipmentService::class)->resolve($shipment->refresh(), $admin))->toThrow(SalesException::class, __('shipments.errors.anonymized'));
    Shipment::query()->whereKey($shipment->id)->update(['state' => 'requested', 'requested_at' => null]);
    RegisterShipment::dispatchSync($shipment->id);
    app(ShipmentService::class)->followRegistration($shipment->refresh());

    expect($shipment->refresh()->tracking_number)->toBeNull()->and($shipment->carrier_ref)->toBeNull()
        ->and($order->refresh()->tracking_number)->toBeNull();
});

it('lets a mistyped destination of a fixed-method order be corrected after a refusal (SH-04)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    // An order of a method without delivery data.
    OrderDelivery::query()->where('order_id', $order->id)->delete();
    $this->actingAs($admin);
    config()->set('shop.fake_carrier', ['create' => 'refusal']);
    $first = createShipment($order->refresh(), $admin, ['destination' => Destination::make('63', 'Сомара', '443000')]);
    expect($first->state)->toBe(ShipmentState::Failed);
    config()->set('shop.fake_carrier', []);

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->mountAction('create_shipment')->assertActionDataSet(['city' => 'Сомара'])
        ->setActionData(['city' => 'Самара', 'declared_value' => '1000', 'cod' => '0'])->callMountedAction()->assertHasNoActionErrors();

    $second = Shipment::query()->latest('id')->first();
    expect($second->state)->toBe(ShipmentState::Registered)->and(OrderDelivery::query()->where('order_id', $order->id)->sole()->city)->toBe('Самара')
        ->and(app(ShipmentService::class)->buildRequest($second)->destination->city)->toBe('Самара');
});

it('replaces a number typed by hand and does not lock the order for it (SH-06, TK-01)', function (): void {
    shipmentShop(['track_manual' => true]);
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    Order::query()->whereKey($order->id)->update(['shipping_carrier' => 'fake', 'tracking_number' => 'HAND0001']);
    $this->artisan('shop:delivery');
    $manual = Shipment::query()->sole();
    expect($manual->is_manual)->toBeTrue()->and(app(ShipmentService::class)->offers($order->refresh()))->toBeTrue();

    $shipment = createShipment($order->refresh(), $admin);
    expect($manual->refresh()->state)->toBe(ShipmentState::Cancelled)->and($order->refresh()->tracking_number)->toBe($shipment->tracking_number);
});

it('needs the switch for the label and for removing a row (SH-01)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    deliverySettings(['shipments_enabled' => false]);

    FetchShipmentLabel::dispatchSync($shipment->id);
    expect($shipment->refresh()->getAttribute('label_path'))->toBeNull()
        ->and(fn () => app(ShipmentService::class)->remove($shipment, $admin))->toThrow(SalesException::class);
});

it('takes no cash on delivery from a changed request without the payment right (SH-07)', function (): void {
    shipmentShop(config: ['cod' => true]);
    $order = courierOrder();

    expect(fn () => createShipment($order, staffWith(['orders.view', 'shipments.view', 'shipments.create']), ['codAmount' => 0]))->toThrow(ShipmentException::class);
});

it('refuses every action without the right (SH-12, NF-127)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    config()->set('shop.fake_carrier', ['create' => 'timeout']);
    $shipment = createShipment($order, $admin);
    $nobody = staffWith(['dashboard.view', 'orders.view']);
    $service = app(ShipmentService::class);

    foreach ([
        fn () => createShipment($order, $nobody),
        fn () => $service->quote($order, shipmentData(), $nobody),
        fn () => $service->resolve($shipment, $nobody),
        fn () => $service->cancel($shipment, $nobody),
        fn () => $service->remove($shipment, $nobody),
        fn () => app(ShipmentTracker::class)->checkNow($shipment, $nobody),
    ] as $action) {
        expect($action)->toThrow(AuthorizationException::class);
    }

    $this->actingAs($nobody);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertActionHidden('create_shipment')->assertActionHidden('shipment_resolve');
});

it('keeps only a real PDF of at most 5 MB as a label (SH-08)', function (string $answer): void {
    shipmentShop();
    $order = courierOrder();
    $shipment = createShipment($order);
    config()->set('shop.fake_carrier', ['label' => $answer]);
    FetchShipmentLabel::dispatchSync($shipment->id);

    expect($shipment->refresh()->getAttribute('label_path'))->toBeNull()->and($shipment->getAttribute('error_text'))->toBe(__('shipments.errors.label'));
    Storage::disk('local')->assertMissing('shipments/'.$shipment->uuid.'.pdf');
})->with(['text', 'huge', 'server']);

it('leaves the shipment registered when the service does not cancel it (SH-09)', function (string $answer): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    config()->set('shop.fake_carrier', ['cancel' => $answer]);

    expect(fn () => app(ShipmentService::class)->cancel($shipment, $admin))->toThrow(SalesException::class)
        ->and($shipment->refresh()->state)->toBe(ShipmentState::Registered)
        ->and($shipment->getAttribute('cancelled_at'))->toBeNull()
        ->and($order->refresh()->tracking_number)->toBe($shipment->tracking_number);

    // A cancellation in progress is not sent twice.
    Shipment::query()->whereKey($shipment->id)->update(['cancelled_at' => now()]);
    config()->set('shop.fake_carrier', []);
    expect(fn () => app(ShipmentService::class)->cancel($shipment->refresh(), $admin))->toThrow(SalesException::class, __('shipments.errors.cancel_running'));
})->with(['server', 'refusal']);

it('tries a hand-over again that the limit of the service held back (SH-05, DL-10)', function (): void {
    shipmentShop();
    $order = courierOrder();
    deliverySettings(['fake_config' => ['environment' => 'production', 'origin_region' => '77', 'origin_city' => 'Москва', 'requests_per_minute' => 1]]);
    AtomicRateLimiter::hit('delivery:rate:fake', 60);
    AtomicRateLimiter::hit('delivery:rate:fake', 60);
    $shipment = createShipment($order);
    expect($shipment->state)->toBe(ShipmentState::Requested)->and($shipment->getAttribute('requested_at'))->toBeNull()->and(createRequests())->toBe(1);

    $this->travel(3)->minutes();
    $this->artisan('shop:delivery')->assertSuccessful();
    expect($shipment->refresh()->state)->toBe(ShipmentState::Registered);
});

it('waits for an asynchronous registration, and gives up after two hours (SH-05)', function (bool $answers): void {
    shipmentShop();
    $order = courierOrder();
    config()->set('shop.fake_carrier', ['create' => 'pending', 'info' => 'pending']);
    $shipment = createShipment($order);
    expect($shipment->state)->toBe(ShipmentState::Requested)->and($shipment->carrier_ref)->not->toBeNull();

    $this->travel(10)->minutes();
    $this->artisan('shop:delivery');
    expect($shipment->refresh()->state)->toBe(ShipmentState::Requested);

    if ($answers) {
        config()->set('shop.fake_carrier', []);
    } else {
        $this->travel(2)->hours();
    }

    $this->artisan('shop:delivery');
    expect($shipment->refresh()->state)->toBe($answers ? ShipmentState::Registered : ShipmentState::Unknown);
})->with([true, false]);

it('hides the test service of demo data where it cannot exist (DL-15)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $this->actingAs($admin);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertSee(__('delivery.carriers.fake'));

    deliverySettings(['shipments_enabled' => false, 'tracking_enabled' => false]);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertDontSee(__('delivery.carriers.fake'));
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('reports inconsistencies only (NF-130) and does nothing while everything is off', function (): void {
    $this->artisan('shop:delivery')->assertSuccessful();
    $this->artisan('shop:delivery', ['--audit' => true])->expectsOutputToContain('0')->assertSuccessful();
});

it('adds at most two queries for the shipment of the order card (NF-129)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    createShipment($order, $admin);
    $this->actingAs($admin);
    DB::enableQueryLog();
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);
    $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/from "?`?shipment/', $q['query']) === 1);

    expect(count($queries))->toBeLessThanOrEqual(2);
});

it('counts a shipment problem in the order list and the list of shipments (TK-10)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    $shipment->forceFill(['problem' => ShipmentProblem::Returning, 'problem_at' => now()])->save();
    $this->actingAs($admin);

    Livewire::test(ListOrders::class)->filterTable('delivery_problems')->assertCanSeeTableRecords([$order]);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->callAction('shipment_problem');
    expect($shipment->refresh()->getAttribute('problem_resolved_at'))->not->toBeNull();
    Livewire::test(ListShipments::class)->filterTable('problems')->assertCanNotSeeTableRecords([$shipment]);
});

it('saves the switches only with the policy and remembers when an automation was switched on (SH-01, TK-07)', function (): void {
    shipmentShop(['shipments_enabled' => false, 'policy_updated' => false]);
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageDeliverySettings::class)
        ->fillForm(['shipments_enabled' => true, 'auto_shipped' => true])->call('save')->assertHasNoFormErrors();
    $settings = app(DeliverySettings::class)->refresh();
    expect($settings->shipments_enabled)->toBeFalse()->and($settings->auto_shipped)->toBeTrue()->and($settings->auto_shipped_since)->not->toBeNull();

    Livewire::test(ManageDeliverySettings::class)
        ->fillForm(['policy_updated' => true, 'shipments_enabled' => true])->call('save')->assertHasNoFormErrors();
    expect($settings->refresh()->shipments_enabled)->toBeTrue()->and($settings->policy_services)->toBe(['fake']);
});

it('sends the service only what the summary names (NF-132, SH-12)', function (): void {
    shipmentShop();
    $order = courierOrder();
    $shipment = createShipment($order);
    $request = app(ShipmentService::class)->buildRequest($shipment);

    expect($request->recipientEmail)->toBeNull()->and($request->comment)->toBeNull()->and($request->address)->toBe('ул. Ленина, 1')
        ->and(array_keys(get_object_vars($request)))->toBe(['uuid', 'orderNumber', 'service', 'tariffCode', 'origin', 'destination', 'pickupPointCode', 'address', 'recipientName', 'recipientPhone', 'recipientEmail', 'weightG', 'lengthMm', 'widthMm', 'heightMm', 'declaredValue', 'codAmount', 'items', 'comment']);
});

it('seeds demo delivery data with every switch off, and removes it again (NF-136)', function (): void {
    User::factory()->admin()->create();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    $settings = app(DeliverySettings::class)->refresh();

    expect(DeliveryZone::query()->count())->toBe(3)->and(PickupPoint::query()->count())->toBe(12)
        ->and(Shipment::query()->count())->toBe(2)
        ->and($settings->zones_enabled)->toBeFalse()->and($settings->carriers_enabled)->toBeFalse()->and($settings->shipments_enabled)->toBeFalse()
        ->and(DeliveryRequest::query()->count())->toBe(0);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect(DeliveryZone::query()->count())->toBe(3)->and(Shipment::query()->count())->toBe(2)->and(PickupPoint::query()->count())->toBe(12);
});

it('refuses the label of an anonymized order even while the file is still there (NF-133)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    FetchShipmentLabel::dispatchSync($shipment->id);
    $this->actingAs($admin)->get(route('admin.shipments.label', $shipment))->assertOk();

    Order::query()->whereKey($order->id)->update(['customer_phone' => '']);
    $this->get(route('admin.shipments.label', $shipment))->assertNotFound();
});

it('keeps the manual number until the shipment is registered (SH-06)', function (): void {
    shipmentShop(['track_manual' => true]);
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    Order::query()->whereKey($order->id)->update(['shipping_carrier' => 'fake', 'tracking_number' => 'HAND0001']);
    $this->artisan('shop:delivery');
    $manual = Shipment::query()->sole();
    $manual->forceFill(['arrived_notified_at' => now()])->save();

    config()->set('shop.fake_carrier', ['create' => 'refusal']);
    expect(createShipment($order->refresh(), $admin)->state)->toBe(ShipmentState::Failed);
    $this->artisan('shop:delivery');

    expect($manual->refresh()->state)->toBe(ShipmentState::Registered)->and($manual->getAttribute('arrived_notified_at'))->not->toBeNull()
        ->and(Shipment::query()->where('is_manual', true)->count())->toBe(1)
        ->and($order->refresh()->tracking_number)->toBe('HAND0001');
});

it('raises no problem when the cancellation is already running (SH-09)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    Shipment::query()->whereKey($shipment->id)->update(['cancelled_at' => now()]);

    expect(app(ShipmentService::class)->cancelWithOrder($order->refresh(), $admin))->toBeTrue()
        ->and($shipment->refresh()->problem)->toBeNull();
});

it('marks a cancellation the service did and the shop could not write down (SH-09)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $shipment = createShipment($order, $admin);
    // Erasing the number from the order fails.
    OrderChange::creating(fn () => throw new RuntimeException('write failed'));

    try {
        expect(fn () => app(ShipmentService::class)->cancel($shipment, $admin))->toThrow(SalesException::class, __('shipments.errors.cancel_not_saved'));
    } finally {
        OrderChange::flushEventListeners();
    }

    expect($shipment->refresh()->state)->toBe(ShipmentState::Registered)->and($shipment->problem)->toBe(ShipmentProblem::CancelFailed)
        ->and($shipment->getAttribute('cancelled_at'))->toBeNull()->and($order->refresh()->tracking_number)->toBe($shipment->tracking_number);
});

it('offers cash on delivery in the form exactly when the service takes it (SH-07)', function (bool $on): void {
    shipmentShop(config: ['cod' => $on]);
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $this->actingAs($admin);
    $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->mountAction('create_shipment');

    expect(app(ShipmentService::class)->takesCod(CarrierCode::Fake))->toBe($on);
    $on ? $page->assertFormFieldVisible('cod') : $page->assertFormFieldHidden('cod');
})->with([true, false]);

it('takes the pickup point chosen in the form, from the city of the order only (SH-03)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $order = courierOrder($admin);
    $this->actingAs($admin);
    $point = PickupPoint::query()->where('code', 'SMR-2')->sole();
    $elsewhere = PickupPoint::query()->where('code', 'KZN-1')->sole();
    $data = ['service' => 'pickup', 'declared_value' => '1000', 'cod' => '0'];

    $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->mountAction('create_shipment')
        ->setActionData(['service' => 'pickup'])
        ->assertFormFieldVisible('pickup_point')
        ->assertFormFieldExists('pickup_point', fn (Select $field): bool => array_key_exists($point->id, $field->getOptions())
            && ! array_key_exists($elsewhere->id, $field->getOptions())
            && array_keys($field->getSearchResults('Садовой')) === [$point->id]);

    $page->setActionData($data + ['pickup_point' => $elsewhere->id])->callMountedAction()->assertHasActionErrors(['pickup_point']);
    expect(Shipment::query()->count())->toBe(0);

    $page->setActionData($data + ['pickup_point' => $point->id])->callMountedAction()->assertHasNoActionErrors();

    $shipment = Shipment::query()->sole();
    $row = OrderDelivery::query()->where('order_id', $order->id)->sole();
    expect($shipment->pickup_point_code)->toBe('SMR-2')->and($shipment->service)->toBe(CarrierService::Pickup)
        ->and($row->pickup_point_id)->toBe($point->id)
        ->and($order->refresh()->delivery_address)->toContain($point->address)
        ->and(OrderChange::query()->where('order_id', $order->id)->where('field', 'pickup_point')->value('new_value'))->toBe($point->address)
        ->and(app(ShipmentService::class)->buildRequest($shipment)->pickupPointCode)->toBe('SMR-2');
});

it('reads the problem column of the order list without a query per order (NF-129)', function (): void {
    shipmentShop();
    $admin = User::factory()->admin()->create();
    $problem = function () use ($admin): void {
        $order = courierOrder($admin);
        createShipment($order, $admin)->forceFill(['problem' => ShipmentProblem::Unreachable, 'problem_at' => now()])->save();
    };
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListOrders::class)->assertSee(ShipmentProblem::Unreachable->label());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $problem();
    $this->actingAs($admin);
    $queries(); // warms the caches of settings and rights
    $one = $queries();

    foreach (range(1, 3) as $i) {
        $problem();
    }

    $this->actingAs($admin);
    $queries();

    expect($queries())->toBe($one);
});
