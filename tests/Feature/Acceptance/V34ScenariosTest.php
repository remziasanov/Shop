<?php

declare(strict_types=1);

use App\Enums\CarrierCheckResult;
use App\Enums\CarrierCode;
use App\Enums\DeliveryPriceSource;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryState;
use App\Enums\HintKind;
use App\Enums\OrderStatus;
use App\Enums\ShipmentState;
use App\Enums\ZoneMiss;
use App\Exceptions\DeliveryZoneException;
use App\Exceptions\ShipmentException;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\DeliveryZones\DeliveryZoneResource;
use App\Filament\Resources\DeliveryZones\Pages\ListDeliveryZones;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Livewire\Storefront\CheckoutDestinationForm;
use App\Mail\ShipmentStatusMail;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\DeliveryCounter;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Delivery\Hints\AddressHints;
use App\Services\Delivery\Hints\DadataClient;
use App\Services\Delivery\OrderWeight;
use App\Services\Delivery\ZoneCatalog;
use App\Services\Delivery\ZoneSaver;
use App\Services\Orders\ManualOrderData;
use App\Settings\SalesSettings;
use App\Support\Money;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/*
 * Acceptance scenario 45 of version 3.4 (TZ section 42): weight and zones, with no external request at all. Scenario 46
 * (delivery services) runs on the built-in test service only, as no real driver exists without a contract; what needs a
 * browser is in the manual check list of docs/PROGRESS.md.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Storage::fake('local');
    Http::preventStrayRequests();
});

it('45. counts the delivery by weight and zones without a single external request', function (): void {
    sales(['stock_tracking' => true, 'min_order_amount' => 0, 'delivery_methods' => [
        ['code' => 'kurer', 'name' => 'Курьер', 'description' => null, 'price' => 30000, 'free_from' => null, 'requires_address' => true, 'is_active' => true],
    ]]);
    $category = Category::factory()->create(['name' => 'Футболки']);
    $shirt = Product::factory()->inCategory($category)->create(['sku' => 'TS-1', 'name' => 'Футболка', 'base_price' => '1200.00', 'stock_qty' => 50]);
    $dumbbell = Product::factory()->inCategory(Category::factory()->create())->create(['sku' => 'GN-5', 'name' => 'Гантель 5 кг', 'base_price' => '2500.00', 'stock_qty' => 50]);
    $others = Product::factory()->inCategory($category)->count(9)->sequence(fn ($s): array => ['sku' => 'X-'.$s->index])->create();
    $admin = User::factory()->admin()->create();

    // After the update: nothing new anywhere, the fixed method is priced as before.
    $this->actingAs($admin);
    Livewire::test(EditProduct::class, ['record' => $shirt->getRouteKey()])->assertFormFieldIsHidden('weight_g');
    Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])->assertFormFieldIsHidden('default_weight_g');
    $this->get(DeliveryZoneResource::getUrl())->assertForbidden();
    $this->get('/admin')->assertDontSee(__('delivery_zones.plural'))->assertDontSee('Пункты выдачи')->assertDontSee('Отправления');
    $old = createManual(manualDataFor($shirt, 'kurer'), $admin);
    expect($old->delivery_price)->toBe('300.00')->and($old->delivery)->toBeNull();

    // Weight: the category default, the dumbbell of its own, an Excel file for ten products.
    deliverySettings(['dimensions_enabled' => true]);
    Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])->fillForm(['default_weight_g' => '0,25'])->call('save')->assertHasNoFormErrors();
    Livewire::test(EditProduct::class, ['record' => $dumbbell->getRouteKey()])
        ->fillForm(['weight_g' => '5,2', 'length_mm' => '30', 'width_mm' => '15', 'height_mm' => '15'])->call('save')->assertHasNoFormErrors();

    Queue::fake();
    $rows = [['Артикул', 'Вес'], ...$others->map(fn (Product $p, int $i): array => [$p->sku, $i === 0 ? '-1' : '0,3'])->all(), [$shirt->sku, '']];
    $import = ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv($rows)));
    expect($import->error_count)->toBe(1)->and(Product::query()->where('weight_g', 300)->count())->toBe(8)
        ->and($shirt->fresh()->weight_g)->toBeNull();

    Livewire::test(EditProduct::class, ['record' => $shirt->getRouteKey()])->assertSee('Сейчас используется: 250 г (из категории „Футболки“)');
    Livewire::test(EditProduct::class, ['record' => $shirt->getRouteKey()])->fillForm(['length_mm' => '30'])->call('save')->assertHasFormErrors(['width_mm']);

    // Zones, a zones method, «free from» 10 000 ₽.
    deliverySettings(['zones_enabled' => true]);
    sales(['delivery_methods' => [
        ...app(SalesSettings::class)->delivery_methods,
        ['code' => 'zones', 'name' => 'Курьерская доставка', 'description' => null, 'kind' => 'zones', 'price' => 0, 'free_from' => 1_000_000, 'requires_address' => false, 'is_active' => true],
    ]]);
    $samara = makeZone('Самара', [['city', '63', 'Самара']], [['1', '200', 1, 1], ['5', '300', 1, 1], ['20', '500', 1, 1]]);
    makeZone('Самарская область', [['region', '63', '']], [['5', '450', 2, 3], ['20', '700', 2, 3]]);
    $rest = makeZone('Остальная Россия', rates: [['5', '650', 4, 8, '60']], data: ['is_default' => true]);

    expect(fn () => makeZone('Ещё', [['city', '63', 'г. Самара']]))->toThrow(DeliveryZoneException::class, '«Самара»');
    Livewire::test(ListDeliveryZones::class)
        ->callAction('checkAddress', ['region' => '63', 'city' => 'Тольятти', 'weight' => '3'])
        ->assertNotified(Notification::make()->info()->persistent()->title('Тольятти')
            ->body('Зона: Самарская область<br>Курьерская доставка: '.Money::format(45000).', 2–3 дня'));

    // A guest with two shirts and the dumbbell (5.7 kg).
    $this->flushSession();
    nextRequest();
    $cart = cartWith($shirt, $dumbbell);
    $cart->items()->where('product_id', $shirt->id)->update(['qty' => 2]);
    resetFormGuard();
    $checkout = livewireWithCart(CheckoutDestinationForm::class, $cart);
    fillCheckout($checkout, 'zones', ['address' => '']);
    $checkout->set('destination.region', '63')->set('destination.city', 'г. Самара')->assertSee(Money::format(50000))->assertSee('1 день');
    $checkout->set('destination.region', '16')->set('destination.city', 'Казань')->assertSee(Money::format(71000))->assertSee('4–8 дней');

    // Over 10 000 ₽ the delivery is free.
    $cart->items()->where('product_id', $dumbbell->id)->update(['qty' => 4]);
    $big = livewireWithCart(CheckoutDestinationForm::class, $cart);
    $big->set('delivery', 'zones')->set('destination.region', '16')->set('destination.city', 'Казань')->assertSee(__('storefront_sales.checkout.free'));
    $cart->items()->where('product_id', $dumbbell->id)->update(['qty' => 1]);

    // A forged price and zone do not reach the order; a changed tariff has to be confirmed.
    $checkout = livewireWithCart(CheckoutDestinationForm::class, $cart);
    fillCheckout($checkout, 'zones', ['address' => '']);
    $checkout->set('destination.region', '16')->set('destination.city', 'Казань')->set('destination.zone_id', $samara->id);
    expect(fn () => $checkout->set('shownDelivery.price', 100))->toThrow(Exception::class);

    DB::table('delivery_zone_rates')->where('zone_id', $rest->id)->update(['price' => '700.00']);
    app(ZoneCatalog::class)->flush();
    sendOrder($checkout)->assertHasErrors(['form'])->assertSee(Money::format(76000));
    expect(Order::query()->where('channel', '!=', 'manual')->count())->toBe(0);
    sendOrder($checkout)->assertHasNoErrors();

    $order = Order::query()->where('channel', '!=', 'manual')->sole();
    expect($order->delivery_method)->toBe('Курьерская доставка')->and($order->delivery_price)->toBe('760.00')
        ->and($order->delivery->zone_name)->toBe('Остальная Россия')->and($order->delivery->city)->toBe('Казань')
        ->and($order->delivery->weight_g)->toBe(5700)->and($order->delivery->price_source)->toBe(DeliveryPriceSource::Zone)
        ->and($order->items()->pluck('weight_g', 'sku')->all())->toBe(['TS-1' => 250, 'GN-5' => 5200]);

    $dumbbell->update(['weight_g' => 6000]);
    expect(app(OrderWeight::class)->of($order->fresh())['parcel']->weightG)->toBe(5700);

    // Outside every zone: hidden, or priced by the manager.
    app(ZoneSaver::class)->save($rest, ['name' => $rest->name, 'is_active' => false, 'rates' => [['method_code' => 'zones', 'weight_to' => '5', 'price' => '700']]], $admin);
    $outside = fn (): Testable => livewireWithCart(CheckoutDestinationForm::class, cartWith($shirt))
        ->set('destination.region', '16')->set('destination.city', 'Казань');
    $outside()->assertDontSee('Курьерская доставка');

    sales(['delivery_methods' => array_map(
        fn (array $row): array => $row['code'] === 'zones' ? ['zone_miss' => ZoneMiss::Manager->value] + $row : $row,
        app(SalesSettings::class)->delivery_methods,
    )]);
    $outside()->assertSee('Курьерская доставка')->assertSee(__('delivery.checkout.manager_price'));

    // A group that may not use the method does not get it.
    $wholesale = CustomerGroup::factory()->create(['allowed_delivery_codes' => ['kurer']]);
    $customer = makeCustomer(['customer_group_id' => $wholesale->id]);
    signInCustomer($this, $customer);
    cartWith($shirt)->forceFill(['customer_id' => $customer->id])->save();
    $this->get('/checkout')->assertOk()->assertDontSee('Курьерская доставка');
    Http::assertNothingSent();
});

/** A manual order of one position with the given method. */
function manualDataFor(Product $product, string $method): ManualOrderData
{
    manualOrders();

    return manualData([manualItem($product)], ['deliveryMethod' => $method, 'deliveryAddress' => 'ул. Примерная, 1']);
}

/** Submits a checkout after the minimum time of the spam guard. */
function sendOrder(Testable $checkout): Testable
{
    resetFormGuard();
    Carbon::setTestNow(now()->addSeconds(5));

    return $checkout->call('submit');
}

it('46. carries an order by a delivery service from the price to the hand-over (test service)', function (): void {
    Carbon::setTestNow('2027-03-01 10:00:00');
    Mail::fake();
    Log::spy();
    $admin = User::factory()->admin()->create();

    // After the update nothing of the services exists and the command is silent.
    $this->actingAs($admin);
    $this->get(ShipmentResource::getUrl())->assertForbidden();
    $this->artisan('shop:delivery')->assertSuccessful();
    expect(DeliveryRequest::query()->count())->toBe(0);

    shipmentShop(['auto_shipped' => true, 'auto_shipped_since' => now()->toIso8601String()]);
    $this->get(ShipmentResource::getUrl())->assertOk();

    // A price of the service at the checkout, then the parcel from the order card. A double click makes one shipment.
    $order = courierOrder($admin);
    expect($order->delivery->carrier)->toBe(CarrierCode::Fake)->and($order->delivery_price)->not->toBe('0.00');
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->callAction('create_shipment', ['declared_value' => '1000', 'cod' => '0'])->assertHasNoActionErrors();
    $shipment = Shipment::query()->sole();
    expect($order->refresh()->tracking_number)->toBe($shipment->tracking_number)
        ->and(fn () => createShipment($order, $admin))->toThrow(ShipmentException::class)
        ->and(Shipment::query()->count())->toBe(1)
        ->and(DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Create->value)->count())->toBe(1);

    // A manager without the right sees no button and is refused.
    $manager = staffWith(['dashboard.view', 'orders.view']);
    $this->actingAs($manager);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertActionHidden('create_shipment')->assertActionHidden('shipment_cancel');
    expect(fn () => createShipment($order, $manager))->toThrow(AuthorizationException::class);
    $this->actingAs($admin);

    // The second order: the answer is lost, the outcome is unknown, «Проверить у службы» finds it.
    $second = courierOrder($admin);
    config()->set('shop.fake_carrier', ['create' => 'timeout']);
    $lost = createShipment($second, $admin);
    expect($lost->state)->toBe(ShipmentState::Unknown);
    config()->set('shop.fake_carrier', []);
    Livewire::test(ViewOrder::class, ['record' => $second->getRouteKey()])->assertActionHidden('create_shipment')->callAction('shipment_resolve');
    expect($lost->refresh()->state)->toBe(ShipmentState::Registered)->and(Shipment::query()->count())->toBe(2);

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->callAction('shipment_label_get');
    $this->get(route('admin.shipments.label', $shipment))->assertOk();

    // The service takes the parcel: «Отправлен» by itself; it arrives: one notice.
    $this->travel(2)->hours();
    $this->artisan('shop:delivery')->assertSuccessful();
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped);
    Carbon::setTestNow('2027-03-04 11:00:00');
    $this->artisan('shop:delivery')->assertSuccessful();
    $this->artisan('shop:delivery')->assertSuccessful();
    Mail::assertSent(ShipmentStatusMail::class, 2);

    // The guest sees the history by the secret link; delivery alone does not complete the order.
    $this->get(route('order.thanks', $order->uuid))->assertOk()->assertSee(__('shipments.delivery_states.arrived'))->assertDontSee('FAKE_ARRIVED');
    Carbon::setTestNow('2027-03-07 11:00:00');
    $this->artisan('shop:delivery')->assertSuccessful();
    expect($order->refresh()->status)->toBe(OrderStatus::Shipped)->and($shipment->refresh()->delivery_state)->toBe(DeliveryState::Delivered);

    // Address hints through the shop, with a daily limit; over it the field is a plain one and orders still go.
    deliverySettings([
        'hints_key' => 'scenario-hint-key', 'hints_check' => ['result' => CarrierCheckResult::Ok->value, 'at' => now()->toIso8601String()],
        'address_hints_enabled' => true, 'hints_daily_limit' => 100,
    ]);
    Http::fake([DadataClient::URL => Http::response(['suggestions' => [['value' => 'г Казань', 'data' => ['region_kladr_id' => '1600000000000', 'city' => 'Казань']]]])]);
    $answer = $this->withSession(['address_hints' => true])->postJson('/address/suggest', ['kind' => 'city', 'q' => 'Каза'])->assertOk();
    expect($answer->json('suggestions.0.city'))->toBe('Казань')->and($answer->getContent())->not->toContain('scenario-hint-key');
    DeliveryCounter::query()->update(['value' => 100]);
    expect(app(AddressHints::class)->suggest(HintKind::City, 'Самара'))->toBe([]);
    Http::assertSentCount(1);

    // The buyer of the first order leaves: nothing of the parcel stays, city and weight do.
    $customer = Customer::factory()->create();
    Order::query()->whereKey($order->id)->update(['customer_id' => $customer->id]);
    app(CustomerAnonymizer::class)->anonymize($customer, $admin, 'admin');
    $shipment->refresh();
    expect($order->refresh()->tracking_number)->toBeNull()->and($shipment->tracking_number)->toBeNull()
        ->and($shipment->getAttribute('label_path'))->toBeNull()->and($shipment->events()->count())->toBe(0)
        ->and($order->delivery->city)->toBe('Самара')->and($order->delivery->weight_g)->toBeGreaterThan(0);

    // No name, phone, address or number in the logs (NF-133).
    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});
