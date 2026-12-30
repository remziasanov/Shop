<?php

declare(strict_types=1);

use App\Enums\CarrierCheckResult;
use App\Enums\CarrierCode;
use App\Enums\CheckStatus;
use App\Enums\DeliveryPriceSource;
use App\Enums\OrderChangeKind;
use App\Enums\OrderStatus;
use App\Enums\QuoteMode;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageSalesSettings;
use App\Filament\Resources\DeliveryRequests\DeliveryRequestResource;
use App\Filament\Resources\DeliveryRequests\Pages\ListDeliveryRequests;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\PickupPoints\Pages\ListPickupPoints;
use App\Filament\Resources\PickupPoints\PickupPointResource;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\PickupPoint;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Delivery\CarrierQuotes;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Destination;
use App\Services\Delivery\ParcelEstimator;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Services\Sales\CheckoutMethods;
use App\Services\System\EnvironmentChecker;
use App\Settings\DeliverySettings;
use App\Settings\SalesSettings;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * DL-04, DL-05, DL-13, DL-14, PP-06, NF-127, NF-131: the settings, the order card and editor, the journal and the list of
 * points in the admin panel.
 */

beforeEach(function (): void {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

function pickupOrder(): Order
{
    carrierShop();
    $point = PickupPoint::query()->where('code', 'SMR-1')->sole();

    $product = sellable(['weight_g' => 1000]);
    // What the checkout page does before the submit: the service is asked and the answer cached.
    app(CarrierQuotes::class)->for([CarrierCode::Fake], Destination::make('63', 'Самара'), app(ParcelEstimator::class)->estimate([['product' => $product, 'variant' => null, 'qty' => 1]]), 100_000, QuoteMode::Storefront);

    return app(OrderService::class)->createFromCart(cartWith($product), new CheckoutData(
        'Иван', '+79990001122', null, 'pvz', null, 'nalicnymi-pri-polucenii', null, true, '127.0.0.1',
        destination: Destination::make('63', 'Самара'), shownDeliveryPrice: 29_000, pickupPointId: $point->id,
    ));
}

it('keeps the keys out of the page and state, and an empty field keeps them (DL-04, NF-131)', function (): void {
    connectedCarriers();

    $page = Livewire::test(ManageDeliverySettings::class)->assertOk()->assertSee('Сохранён, изменить');

    expect($page->html())->not->toContain('test-key-1234')
        ->and(json_encode($page->get('data')))->not->toContain('test-key-1234');

    $page->call('save')->assertHasNoFormErrors();

    expect(app(CarrierManager::class)->secrets(CarrierCode::Fake))->toBe(['token' => 'test-key-1234'])
        ->and(DB::table('settings')->where('group', 'delivery')->where('name', 'fake_secrets')->value('payload'))->not->toContain('test-key-1234');
});

it('switches a service on only with keys and a successful check of these keys (DL-01, DL-05)', function (): void {
    deliverySettings(['dimensions_enabled' => true, 'carriers_enabled' => true]);
    $manager = app(CarrierManager::class);

    Livewire::test(ManageDeliverySettings::class)->fillForm(['fake_enabled' => true])->call('save');
    expect(app(DeliverySettings::class)->refresh()->fake_enabled)->toBeFalse();

    $page = Livewire::test(ManageDeliverySettings::class)
        ->set('data.secret_fake_token', 'wrong')
        ->call('save')
        ->call('checkCarrier', CarrierCode::Fake);
    expect($manager->checked(CarrierCode::Fake))->toBe(CarrierCheckResult::BadKeys);

    $page->set('data.secret_fake_token', 'good-key')->call('save')->call('checkCarrier', CarrierCode::Fake)
        ->fillForm(['fake_enabled' => true])->call('save');

    expect($manager->enabled(CarrierCode::Fake))->toBeTrue()
        ->and(json_encode(AdminAuditEntry::query()->get()->pluck('data')))->not->toContain('good-key');

    // A new key voids the check: the service stops acting.
    $page->set('data.secret_fake_token', 'other-key')->call('save');
    expect($manager->checked(CarrierCode::Fake))->toBeNull()->and($manager->enabled(CarrierCode::Fake))->toBeFalse();

    $page->call('deleteCarrierKeys', CarrierCode::Fake);
    expect($manager->secrets(CarrierCode::Fake))->toBe([])->and(app(DeliverySettings::class)->refresh()->fake_enabled)->toBeFalse();
});

it('keeps every real service off and unswitchable while it has no driver (owner: no contracts yet)', function (): void {
    deliverySettings(['dimensions_enabled' => true, 'carriers_enabled' => true]);

    Livewire::test(ManageDeliverySettings::class)
        ->assertSee('СДЭК')->assertSee('Почта России')->assertSee('Boxberry')->assertSee('Яндекс Доставка')
        ->assertSee('Служба подключается после заключения договора и настройки разработчиком')
        ->assertDontSee('драйвер')
        ->assertDontSee('data.cdek_enabled', false)
        // A state sent by hand is not a field of the form: nothing is saved.
        ->set('data.cdek_enabled', true)->set('data.pochta_enabled', true)->set('data.boxberry_enabled', true)->set('data.yandex_enabled', true)
        ->call('save')->assertHasNoFormErrors();

    $settings = app(DeliverySettings::class)->refresh();
    expect([$settings->cdek_enabled, $settings->pochta_enabled, $settings->boxberry_enabled, $settings->yandex_enabled])->toBe([false, false, false, false]);

    // Even a stored «on» does not make a service without a driver act.
    deliverySettings(['cdek_enabled' => true, 'cdek_secrets' => ['token' => 'x-key-1234']]);
    expect(app(CarrierManager::class)->enabled(CarrierCode::Cdek))->toBeFalse()
        ->and(app(DeliveryFeatures::class)->carrier(CarrierCode::Cdek))->toBeFalse();
});

it('never offers the test service outside local and testing (DL-15)', function (): void {
    carrierShop();
    // The journal keeps history; a real shop has none of the test service.
    DeliveryRequest::query()->delete();
    app()->detectEnvironment(fn (): string => 'production');

    Livewire::test(ManageDeliverySettings::class)->assertDontSee('Тестовая служба');
    expect(app(CheckoutMethods::class)->deliveries())->toHaveCount(1)
        ->and(app(CarrierManager::class)->enabledCodes())->toBe([]);
    expect(array_map(fn (CarrierCode $c): string => $c->value, app(CarrierManager::class)->listed()))->not->toContain('fake');
});

it('lets only the right holder check, sync and delete keys', function (): void {
    connectedCarriers();
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ManageDeliverySettings::class)->assertForbidden();
});

it('saves a carrier method with money in kopecks and keeps it while the services are off', function (): void {
    carrierShop(['fallback_price' => 50_000, 'surcharge' => -1_000]);

    Livewire::test(ManageSalesSettings::class)->call('save')->assertHasNoFormErrors();
    $row = fn (): array => app(SalesSettings::class)->refresh()->delivery_methods[2];
    expect([$row()['kind'], $row()['fallback_price'], $row()['surcharge']])->toBe(['carrier', 50_000, -1_000]);

    deliverySettings(['carriers_enabled' => false]);
    Livewire::test(ManageSalesSettings::class)->call('save')->assertHasNoFormErrors();
    expect([$row()['carrier'], $row()['fallback_price'], $row()['surcharge']])->toBe(['fake', 50_000, -1_000]);
});

it('shows the service and the point in the order card and marks a closed one (DL-12, PP-10)', function (): void {
    $order = pickupOrder();

    $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()
        ->assertSee('Тестовая служба')->assertSee('ул. Ленина, 10')->assertDontSee('Пункт выдачи закрыт');

    $order->delivery->forceFill(['pickup_point_gone_at' => now()])->save();
    $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertSee('Пункт выдачи закрыт');
    Livewire::test(ListOrders::class)->filterTable('pickup_point_gone', true)->assertCanSeeTableRecords([$order]);
});

it('changes the point in the editor, logs it and keeps the price source (DL-13)', function (): void {
    $order = pickupOrder();
    $point = PickupPoint::query()->where('code', 'SMR-2')->sole();

    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])
        ->fillForm(['delivery_pickup' => $point->id])
        ->call('save')
        ->assertHasNoErrors();

    $order->refresh();

    expect($order->delivery?->pickup_point_code)->toBe('SMR-2')
        ->and($order->delivery->price_source)->toBe(DeliveryPriceSource::Carrier)
        ->and($order->delivery->tariff_code)->toBe('FAKE-PVZ')
        ->and($order->delivery_address)->toContain('Ново-Садовая')
        ->and(OrderChange::query()->where('kind', OrderChangeKind::Delivery->value)->where('field', 'pickup_point')->exists())->toBeTrue();
});

it('clears the point of an anonymized customer (NF-133)', function (): void {
    $customer = Customer::factory()->create();
    $order = pickupOrder();
    // A staff member moves the point first: the journal of changes then holds both addresses.
    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])
        ->fillForm(['delivery_pickup' => PickupPoint::query()->where('code', 'SMR-2')->sole()->id])
        ->call('save')
        ->assertHasNoErrors();
    $order->refresh();
    $journal = fn (): string => (string) json_encode(OrderChange::query()->where('order_id', $order->id)->get(['old_value', 'new_value'])->toArray(), JSON_UNESCAPED_UNICODE);
    expect($journal())->toContain('Ново-Садовая')->toContain('ул. Ленина');
    $order->forceFill(['customer_id' => $customer->id, 'status' => OrderStatus::Cancelled])->save();
    $customer->forceFill(['last_pickup_point_id' => $order->delivery->pickup_point_id])->save();

    app(CustomerAnonymizer::class)->anonymize($customer, $this->admin);

    expect($order->delivery->refresh()->pickup_point)->toBeNull()->and($order->delivery->pickup_point_id)->toBeNull()
        ->and($customer->refresh()->last_pickup_point_id)->toBeNull()
        ->and($journal())->not->toContain('Ново-Садовая')->not->toContain('ул. Ленина')
        ->and(OrderChange::query()->where('order_id', $order->id)->where('field', 'pickup_point')->exists())->toBeTrue();
});

it('lists the points and the journal only with the right and the switches (PP-06, DL-14)', function (): void {
    expect(PickupPointResource::canViewAny())->toBeFalse()->and(DeliveryRequestResource::canViewAny())->toBeFalse();

    carrierShop();
    $point = PickupPoint::query()->where('code', 'SMR-1')->sole();

    expect(PickupPointResource::canViewAny())->toBeTrue()->and(DeliveryRequestResource::canViewAny())->toBeTrue();
    $this->get(DeliveryRequestResource::getUrl())->assertOk();

    Livewire::test(ListPickupPoints::class)->searchTable('Ново-Садовая')->assertCanNotSeeTableRecords([$point])
        ->searchTable('Ленина')->assertCanSeeTableRecords([$point])
        ->callTableAction('toggleHidden', $point);
    expect($point->refresh()->hidden_by_staff)->toBeTrue();

    $this->actingAs(User::factory()->manager()->create());
    Livewire::test(ListPickupPoints::class)->assertTableActionHidden('toggleHidden', $point);
    $this->get(DeliveryRequestResource::getUrl())->assertForbidden();
});

it('cannot switch the services on where no driver exists (DL-01)', function (): void {
    deliverySettings(['dimensions_enabled' => true]);
    app()->detectEnvironment(fn (): string => 'production');

    Livewire::test(ManageDeliverySettings::class)
        ->assertSee('Пока не подключена ни одна служба')
        ->assertDontSee('драйвер')
        ->assertFormFieldIsDisabled('carriers_enabled')
        ->set('data.carriers_enabled', true)
        ->call('save');

    expect(app(DeliverySettings::class)->refresh()->carriers_enabled)->toBeFalse();

    // A stored «on», from a copied database, does nothing either.
    deliverySettings(['carriers_enabled' => true]);
    expect(app(DeliveryFeatures::class)->carriers())->toBeFalse()->and(app(DeliveryFeatures::class)->addressPriced())->toBeFalse();
});

it('switches the map on only after the privacy policy was supplemented (NF-132)', function (): void {
    carrierShop();

    Livewire::test(ManageDeliverySettings::class)
        ->assertFormFieldIsDisabled('pickup_map_enabled')
        ->fillForm(['policy_updated' => true])
        ->assertFormFieldIsEnabled('pickup_map_enabled')
        ->fillForm(['pickup_map_enabled' => true])
        ->set('data.map_key_input', 'map-key-123')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(DeliveryFeatures::class)->pickupMap())->toBeTrue()
        ->and(json_encode(AdminAuditEntry::query()->get()->pluck('data')))->toContain('policy_updated');

    deliverySettings(['policy_updated' => false]);
    expect(app(DeliveryFeatures::class)->pickupMap())->toBeFalse();
});

it('warns in shop:doctor about a public site that is not production (DL-15)', function (string $url, string $environment, CheckStatus $status): void {
    config(['app.url' => $url]);
    app()->detectEnvironment(fn (): string => $environment);

    expect(collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'app_env')?->status)->toBe($status);
})->with([
    ['https://shop.example.ru', 'local', CheckStatus::Warning],
    ['https://shop.example.ru', 'production', CheckStatus::Ok],
    ['http://localhost:8000', 'local', CheckStatus::Ok],
    ['http://shop.test', 'local', CheckStatus::Ok],
]);

it('switches a stored «on» off on save while no service can be connected, and locks pickup points', function (): void {
    deliverySettings(['dimensions_enabled' => true, 'carriers_enabled' => true]);
    app()->detectEnvironment(fn (): string => 'production');

    Livewire::test(ManageDeliverySettings::class)
        ->assertFormFieldIsDisabled('carriers_enabled')
        ->assertFormFieldIsDisabled('pickup_enabled')
        ->call('save')
        ->assertHasNoFormErrors();

    // It does not come back by itself once a service can be connected.
    expect(app(DeliverySettings::class)->refresh()->carriers_enabled)->toBeFalse();
});

it('shows the order and the shipment of a journal row on demand, with one query for the orders (DL-14)', function (): void {
    carrierShop();
    DeliveryRequest::query()->delete();
    $orders = Order::factory()->count(3)->create();
    $rows = $orders->map(fn (Order $order): DeliveryRequest => DeliveryRequest::factory()->create(['order_id' => $order->id]));
    $this->actingAs(User::factory()->admin()->create());

    $page = Livewire::test(ListDeliveryRequests::class);

    // Hidden until the columns are switched on: nothing is read for them.
    foreach (['order.number', 'shipment_id'] as $column) {
        expect($page->instance()->getTable()->getColumn($column)->isToggledHidden())->toBeTrue();
    }

    DB::enableQueryLog();
    $page->toggleAllTableColumns();

    foreach (['order.number', 'shipment_id'] as $column) {
        expect($page->instance()->getTable()->getColumn($column)->isToggledHidden())->toBeFalse();
    }

    $loads = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/from [`"]orders[`"] where [`"]orders[`"]\.[`"]id[`"] in/', $q['query']) === 1);
    $single = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/from [`"]orders[`"] where [`"]orders[`"]\.[`"]id[`"] = /', $q['query']) === 1);
    expect($loads)->not->toBeEmpty()->and($single)->toBeEmpty();
    $page->assertTableColumnStateSet('order.number', $orders[0]->number, $rows[0]);
});
