<?php

declare(strict_types=1);

use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use App\Enums\PromoType;
use App\Enums\ZoneMiss;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Livewire\Storefront\CheckoutDestinationForm;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\OrderPlacedCustomerMail;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Delivery\Destination;
use App\Services\Delivery\ZoneCatalog;
use App\Services\Delivery\ZoneSaver;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * DZ-02, DZ-03, DZ-08, DL-12, DL-13, NF-126, NF-129: zones in the checkout, the editor and the cabinet.
 */

beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
});

/** Zones on with «Область» (Samara region): 300 ₽ up to 5 kg, 1–2 days; unit weight 1 kg. */
function zonesCheckout(array $method = []): Product
{
    zonesShop($method);
    makeZone('Область', [['region', '63', '']], [['5', '300', 1, 2]]);

    return sellable(['weight_g' => 1000]);
}

function destinationCheckout(Product $product, string $delivery = 'zones'): Testable
{
    $component = livewireWithCart(CheckoutDestinationForm::class, cartWith($product));
    fillCheckout($component, $delivery, ['address' => '']);

    return $component->set('destination.region', '63')->set('destination.city', 'г. Самара');
}

function submitForm(Testable $component): Testable
{
    resetFormGuard();
    Carbon::setTestNow(now()->addSeconds(5));

    return $component->call('submit');
}

/** @return list<string> */
function queriesOfCheckout(Closure $render): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $render();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

function withoutRandom(string $html): string
{
    return (string) preg_replace(
        ['/wire:snapshot="[^"]*"/', '/wire:(id|effects)="[^"]*"/', '/promo-input-\w+/', '/lw-\d+-\d+/', '/eyJpdiI6[\w=+\/]+/', '/data-wl-owner="\w+"/'],
        '',
        $html,
    );
}

/** @return list<string> the property names of the component state */
function stateKeys(string $html): array
{
    preg_match('/wire:snapshot="([^"]*)"/', $html, $match);

    return array_keys(json_decode(html_entity_decode($match[1] ?? '{}', ENT_QUOTES), true)['data'] ?? []);
}

it('leaves the checkout exactly as it was while everything is off (NF-126, NF-129)', function (): void {
    $this->travelTo('2026-12-25 12:00:00');
    $product = sellable(['weight_g' => 1000]);
    $cart = cartWith($product);
    $render = fn (): string => livewireWithCart(CheckoutForm::class, $cart)->html(false);
    $render();
    $before = $render();
    $queries = queriesOfCheckout($render);

    // Zones configured and then switched off: a zones row and a zone stay in the database.
    zonesCheckout();
    deliverySettings(['zones_enabled' => false, 'dimensions_enabled' => false]);
    sales(['delivery_methods' => array_merge(app(SalesSettings::class)->delivery_methods, [])]);
    $render();
    $after = $render();
    $afterQueries = queriesOfCheckout($render);

    expect($afterQueries)->toHaveCount(count($queries))
        ->and(implode(' ', $afterQueries))->not->toMatch('/delivery_|order_deliveries|pickup_points|shipments/')
        ->and($after)->not->toContain('data-destination', __('delivery.checkout.region'))
        ->and(stateKeys($after))->toBe(stateKeys($before))->not->toContain('destination', 'shownDelivery');
    $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk()->assertDontSee('data-destination', false);
});

it('renders the same checkout page whatever delivery data exists while off (NF-126)', function (): void {
    $this->travelTo('2026-12-25 12:00:00');
    sales(['min_order_amount' => 0]);
    $cart = cartWith(sellable());
    $render = fn (): string => withoutRandom(livewireWithCart(CheckoutForm::class, $cart)->html(false));
    $render();
    $before = $render();

    deliverySettings(['zones_enabled' => true]);
    makeZone('Область', [['region', '63', '']]);

    // The switch alone changes nothing without a zones method; off again changes nothing either.
    expect($render())->toBe($before);
    deliverySettings(['zones_enabled' => false]);
    expect($render())->toBe($before);
});

it('mounts the destination form only when a zones method is offered (DZ-03)', function (): void {
    $product = zonesCheckout();
    $cart = cartWith($product);

    $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk()->assertSeeLivewire(CheckoutDestinationForm::class)->assertSee('data-destination', false);

    deliverySettings(['zones_enabled' => false]);
    $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk()->assertSeeLivewire(CheckoutForm::class)->assertDontSee('data-destination', false);
});

it('shows the price and term for the address and creates the order with its data (DZ-08, DL-12)', function (): void {
    $product = zonesCheckout();
    $component = livewireWithCart(CheckoutDestinationForm::class, cartWith($product));
    $component->assertSee(__('delivery.checkout.choose_address'));
    fillCheckout($component, 'zones', ['address' => '']);
    $component->set('destination.region', '63')->set('destination.city', 'г. Самара')->set('destination.postal', '443001')
        ->assertSee('1–2 дня')->assertSee(Money::format(30000));
    submitForm($component)->assertHasNoErrors();

    $order = Order::query()->sole();
    $delivery = $order->delivery;

    expect($order->delivery_price)->toBe('300.00')->and($order->total)->toBe('1300.00')->and($order->delivery_method)->toBe('Курьерская доставка')
        ->and($delivery->kind)->toBe(DeliveryKind::Zones)->and($delivery->zone_name)->toBe('Область')->and($delivery->city_key)->toBe('самара')
        ->and($delivery->region_code)->toBe('63')->and($delivery->postal_code)->toBe('443001')->and($delivery->weight_g)->toBe(1000)
        ->and($delivery->price_source)->toBe(DeliveryPriceSource::Zone)->and($delivery->price_confirmed)->toBeTrue()
        ->and($delivery->calculated_price)->toBe('300.00')->and([$delivery->days_min, $delivery->days_max])->toBe([1, 2]);
});

it('requires the region and the city for a zones method only', function (): void {
    $product = zonesCheckout();
    $component = fillCheckout(livewireWithCart(CheckoutDestinationForm::class, cartWith($product)), 'zones', ['address' => '']);

    submitForm($component)->assertHasErrors(['destination.region', 'destination.city']);
    submitForm(fillCheckout($component, 'samovyvoz', []))->assertHasNoErrors();
    expect(Order::query()->sole()->delivery)->toBeNull();
});

it('ignores a price from the request and asks to confirm a changed one (DZ-08)', function (): void {
    $product = zonesCheckout();
    $component = destinationCheckout($product)->assertSee(Money::format(30000));

    DB::table('delivery_zone_rates')->update(['price' => '350.00']);
    app(ZoneCatalog::class)->flush();

    submitForm($component)->assertHasErrors(['form'])->assertSee(Money::format(35000));
    expect(Order::query()->count())->toBe(0);
    submitForm($component)->assertHasNoErrors();
    expect(Order::query()->sole()->delivery_price)->toBe('350.00');

    // The locked price cannot be changed by the browser.
    expect(fn () => destinationCheckout($product)->set('shownDelivery.price', 1))->toThrow(Exception::class);
});

it('refuses a zones order without a destination or outside the zones in the service (DZ-06)', function (): void {
    $product = zonesCheckout();
    $order = fn (?Destination $destination) => app(OrderService::class)->createFromCart(cartWith($product), new CheckoutData(
        name: 'Иван', phone: '8 (900) 123-45-67', email: null, deliveryKey: 'zones', address: null,
        paymentKey: 'nalicnymi-pri-polucenii', comment: null, consent: true, ip: '127.0.0.1', destination: $destination,
    ));

    expect(fn () => $order(null))->toThrow(SalesException::class)
        ->and(fn () => $order(Destination::make('16', 'Казань')))->toThrow(SalesException::class)
        ->and(Order::query()->count())->toBe(0);
});

it('takes the manager price outside the zones and marks it unconfirmed (DZ-06, DL-11)', function (): void {
    $product = zonesCheckout(['zone_miss' => ZoneMiss::Manager->value]);
    $component = destinationCheckout($product)->set('destination.region', '16')->set('destination.city', 'Казань')
        ->assertSee(__('delivery.checkout.manager_price'));
    submitForm($component)->assertHasNoErrors();
    $order = Order::query()->sole();

    expect($order->delivery_price)->toBe('0.00')->and($order->delivery->price_source)->toBe(DeliveryPriceSource::Manager)
        ->and($order->delivery->price_confirmed)->toBeFalse();
    $this->get(route('order.thanks', ['uuid' => $order->uuid]))->assertSee(__('delivery.checkout.manager_price'));
});

it('says why nothing can be delivered and does not place the order (DZ-06)', function (): void {
    zonesShop();
    sales(['delivery_methods' => [['code' => 'zones', 'name' => 'Курьер', 'kind' => 'zones', 'price' => 0, 'is_active' => true]]]);
    deliverySettings(['no_delivery_text' => 'Позвоните нам']);
    $component = destinationCheckout(sellable(), 'zones')->assertSee('Позвоните нам');

    submitForm($component)->assertHasErrors(['delivery']);
    expect(Order::query()->count())->toBe(0);
});

it('does not offer the method to a group that may not use it (CG-09)', function (): void {
    zonesCheckout();
    $customer = Customer::factory()->create();
    $customer->group->update(['allowed_delivery_codes' => ['samovyvoz']]);
    signInCustomer($this, $customer);
    cartWith(sellable())->forceFill(['customer_id' => $customer->id])->save();

    $this->get('/checkout')->assertOk()->assertSeeLivewire(CheckoutForm::class)->assertDontSee('Курьерская доставка');
});

it('prices every method for the address with at most two more queries (NF-129)', function (): void {
    $product = zonesCheckout();
    $cart = cartWith($product);
    // The same cart and the same kind of request: the plain checkout against the one with the destination.
    $plain = livewireWithCart(CheckoutForm::class, $cart);
    $zones = destinationCheckout($product);
    $plainQueries = queriesOfCheckout(fn () => $plain->set('delivery', 'samovyvoz'));
    $zoneQueries = queriesOfCheckout(fn () => $zones->set('destination.city', 'Тольятти'));

    expect(count($zoneQueries))->toBeLessThanOrEqual(count($plainQueries) + 2);
});

it('fills the region and city from the address book (DZ-03, CA-09)', function (): void {
    $product = zonesCheckout();
    $customer = Customer::factory()->create();
    $address = new CustomerAddress(['label' => 'Дом', 'recipient_name' => 'Анна', 'phone' => '+79001234567', 'address' => 'ул. Ленина, 1', 'region_code' => '63', 'city' => 'Самара', 'postal_code' => '443001', 'is_default' => true]);
    $address->customer_id = $customer->id;
    $address->save();
    signInCustomer($this, $customer);
    cartWith($product)->forceFill(['customer_id' => $customer->id])->save();

    $html = (string) $this->get('/checkout')->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $matches);
    $state = collect($matches[1])->map(fn (string $raw): array => json_decode(html_entity_decode($raw), true) ?: [])
        ->first(fn (array $snapshot): bool => ($snapshot['memo']['name'] ?? '') === 'storefront.checkout-destination-form');

    expect(json_encode($state['data']['destination'], JSON_UNESCAPED_UNICODE))->toContain('"63"', 'Самара', '443001');
});

it('saves the structured address in the cabinet only while zones are on (DZ-03)', function (): void {
    $customer = Customer::factory()->create();
    signInCustomer($this, $customer);
    $data = ['label' => 'Дом', 'recipient_name' => 'Анна', 'phone' => '+79001234567', 'address' => 'ул. Ленина, 1', 'region_code' => '63', 'city' => 'Самара', 'postal_code' => '443001'];

    $this->get(route('customer.addresses'))->assertDontSee('data-address-region', false);
    $this->post(route('customer.addresses.store'), $data)->assertSessionHasNoErrors();
    expect(CustomerAddress::query()->sole()->city)->toBeNull();

    deliverySettings(['zones_enabled' => true]);
    nextRequest();
    $this->get(route('customer.addresses'))->assertSee('data-address-region', false);
    $id = CustomerAddress::query()->sole()->id;
    $this->post(route('customer.addresses.update', $id), $data)->assertSessionHasNoErrors();
    expect(CustomerAddress::query()->sole()->only(['region_code', 'city', 'postal_code']))->toBe(['region_code' => '63', 'city' => 'Самара', 'postal_code' => '443001']);
    $this->post(route('customer.addresses.update', $id), ['region_code' => '00'] + $data)->assertSessionHasErrors('region_code');
});

it('recalculates in the editor, logs the destination and warns about a changed weight (DL-13)', function (): void {
    $product = zonesCheckout();
    submitForm(destinationCheckout($product))->assertHasNoErrors();
    $order = Order::query()->sole();
    $admin = User::factory()->admin()->create();
    $editor = app(OrderEditor::class);
    $data = EditData::fromOrder($order->load('items'));

    expect($editor->preview($order->id, $data, $admin)->hasChanges())->toBeFalse();

    $items = $data->items;
    $items[0] = new EditItem($items[0]->itemId, $items[0]->productId, $items[0]->variantId, 3, $items[0]->price);
    $plan = $editor->preview($order->id, $data->with(['items' => $items]), $admin);
    expect($plan->warnings)->toContain(__('delivery.editor.weight_changed', ['old' => '1 кг', 'new' => '3 кг']));

    $editor->apply($order->id, $order->version, $data->with(['destination' => Destination::make('63', 'Тольятти'), 'deliveryPrice' => 40000]), $admin);
    $order->refresh();
    $row = OrderDelivery::query()->sole();

    expect($row->city)->toBe('Тольятти')->and($row->price_source)->toBe(DeliveryPriceSource::Manager)->and($row->price_confirmed)->toBeTrue()
        ->and(OrderChange::query()->where('field', 'destination')->sole()->new_value)->toContain('Тольятти');

    $editor->apply($order->id, $order->version, EditData::fromOrder($order->load('items'))->with(['deliveryMethod' => 'Самовывоз', 'deliveryPrice' => 0]), $admin);
    expect(OrderDelivery::query()->count())->toBe(0);
});

it('calculates the price with the button of the editor page (DL-13)', function (): void {
    $product = zonesCheckout();
    submitForm(destinationCheckout($product))->assertHasNoErrors();
    $order = Order::query()->sole();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])
        ->assertSet('data.delivery_city', 'г. Самара')
        ->set('data.delivery_price', '1')
        ->callFormComponentAction('delivery_price', 'calculateDelivery')
        ->assertSet('data.delivery_price', '300.00');
});

it('creates a manual zones order with the tariff price and its data (DL-13, DO-06)', function (): void {
    $product = zonesCheckout();
    manualOrders();
    $admin = User::factory()->admin()->create();

    expect(fn () => createManual(manualData([manualItem($product)], ['deliveryMethod' => 'zones']), $admin))->toThrow(SalesException::class);

    $order = createManual(manualData([manualItem($product)], ['deliveryMethod' => 'zones', 'destination' => Destination::make('63', 'Самара')]), $admin);
    expect($order->delivery_price)->toBe('300.00')->and($order->delivery->price_source)->toBe(DeliveryPriceSource::Zone)->and($order->delivery->city)->toBe('Самара');

    $this->actingAs($admin);
    Livewire::test(CreateOrder::class)
        ->assertFormFieldIsHidden('delivery_city')
        ->set('data.delivery_method', 'zones')
        ->assertFormFieldIsVisible('delivery_city');
});

it('shows the delivery data in the order card and filters the unconfirmed ones (DL-11, DL-12)', function (): void {
    $product = zonesCheckout(['zone_miss' => ZoneMiss::Manager->value]);
    submitForm(destinationCheckout($product)->set('destination.region', '16')->set('destination.city', 'Казань'))->assertHasNoErrors();
    $order = Order::query()->sole();
    $this->actingAs(User::factory()->admin()->create());

    $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->assertSee(__('delivery.order.unconfirmed'))->assertSee('Республика Татарстан');
    Livewire::test(ListOrders::class)->filterTable('delivery_unconfirmed')->assertCanSeeTableRecords([$order]);
});

it('clears the index of the delivery data when the customer is anonymized (NF-133)', function (): void {
    $product = zonesCheckout();
    $customer = Customer::factory()->create();
    submitForm(destinationCheckout($product)->set('destination.postal', '443001'))->assertHasNoErrors();
    Order::query()->update(['customer_id' => $customer->id]);

    app(CustomerAnonymizer::class)->anonymize($customer);
    $row = OrderDelivery::query()->sole();

    expect($row->postal_code)->toBeNull()->and($row->city)->not->toBeNull()->and($row->weight_g)->toBe(1000);
});

it('adds at most two queries to the order card (NF-129)', function (): void {
    $product = zonesCheckout();
    submitForm(destinationCheckout($product))->assertHasNoErrors();
    $order = Order::query()->sole();
    $this->actingAs(User::factory()->admin()->create());
    $url = OrderResource::getUrl('view', ['record' => $order]);
    $count = function () use ($url): array {
        $this->get($url)->assertOk();

        return queriesOfCheckout(fn () => $this->get($url)->assertOk());
    };

    deliverySettings(['zones_enabled' => false, 'dimensions_enabled' => false]);
    $off = $count();
    deliverySettings(['zones_enabled' => true, 'dimensions_enabled' => true]);
    $on = $count();

    expect(count($on))->toBeLessThanOrEqual(count($off) + 2);
});

/** One request that carries the changed fields together with the submit, as Enter in a field or a fast click does. */
function submitWith(Testable $component, array $updates): Testable
{
    resetFormGuard();
    Carbon::setTestNow(now()->addSeconds(5));

    return $component->update(calls: [['method' => 'submit', 'params' => [], 'path' => '']], updates: $updates);
}

it('asks to confirm a price the page never showed: the city arrives with the submit (DZ-08)', function (): void {
    $product = zonesCheckout();
    $component = fillCheckout(livewireWithCart(CheckoutDestinationForm::class, cartWith($product)), 'zones', ['address' => '']);
    $component->set('destination.region', '63')->assertDontSee(Money::format(30000));

    submitWith($component, ['destination.city' => 'Самара'])->assertHasErrors(['form'])
        ->assertSee(__('delivery.errors.price_unseen', ['price' => Money::format(30000)]));
    expect(Order::query()->count())->toBe(0);

    submitForm($component)->assertHasNoErrors();
    expect(Order::query()->sole()->delivery_price)->toBe('300.00');
});

it('asks to confirm when the method changes in the same request as the submit (DZ-08)', function (): void {
    $product = zonesCheckout();
    $component = destinationCheckout($product, 'samovyvoz')->assertSet('delivery', 'samovyvoz');

    submitWith($component, ['delivery' => 'zones'])->assertHasErrors(['form']);
    expect(Order::query()->count())->toBe(0);

    submitForm($component)->assertHasNoErrors();
    expect(Order::query()->sole()->delivery_price)->toBe('300.00');
});

it('refuses a method forced for an address it does not serve (DZ-06)', function (): void {
    $product = zonesCheckout();
    $component = destinationCheckout($product)->set('destination.region', '16')->set('destination.city', 'Казань')->assertSet('delivery', 'samovyvoz');

    submitWith($component, ['delivery' => 'zones'])->assertHasErrors();
    expect(Order::query()->count())->toBe(0);
});

it('takes the delivery off with a free delivery code and keeps the tariff price (DZ-07, DZ-10)', function (): void {
    $product = zonesCheckout();
    PromoCode::factory()->create(['code' => 'FREESHIP', 'type' => PromoType::FreeDelivery, 'value' => null]);
    $cart = cartWith($product);
    $cart->forceFill(['promo_code' => 'FREESHIP', 'promo_applied_manually' => true])->save();
    $component = fillCheckout(livewireWithCart(CheckoutDestinationForm::class, $cart), 'zones', ['address' => '']);
    $component->set('destination.region', '63')->set('destination.city', 'Самара')->assertSee(__('storefront_sales.checkout.free'));

    submitForm($component)->assertHasNoErrors();
    $order = Order::query()->sole();

    expect($order->delivery_price)->toBe('0.00')->and($order->total)->toBe('1000.00')->and($order->promo_code)->toBe('FREESHIP')
        ->and($order->delivery->price_source)->toBe(DeliveryPriceSource::Free)->and($order->delivery->calculated_price)->toBe('300.00')
        ->and($order->delivery->price_confirmed)->toBeTrue();
});

it('lets the manager confirm a delivery price of 0 (DL-11, DL-13)', function (): void {
    $product = zonesCheckout(['zone_miss' => ZoneMiss::Manager->value]);
    submitForm(destinationCheckout($product)->set('destination.region', '16')->set('destination.city', 'Казань'))->assertHasNoErrors();
    $order = Order::query()->sole();
    $admin = User::factory()->admin()->create();
    $data = EditData::fromOrder($order->load('items'));

    expect(app(OrderEditor::class)->preview($order->id, $data, $admin)->hasChanges())->toBeFalse();

    $this->actingAs($admin);
    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])
        ->assertFormFieldIsVisible('delivery_confirm')
        ->set('data.delivery_confirm', true)
        ->call('save');

    $order->refresh();
    $row = OrderDelivery::query()->sole();

    expect($row->price_confirmed)->toBeTrue()->and($row->price_source)->toBe(DeliveryPriceSource::Manager)->and($order->delivery_price)->toBe('0.00')
        ->and(OrderChange::query()->where('field', 'delivery_confirmed')->count())->toBe(1);
    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])->assertFormFieldIsHidden('delivery_confirm');
});

it('says in the order mail that the manager prices the delivery (DL-11)', function (): void {
    $product = zonesCheckout(['zone_miss' => ZoneMiss::Manager->value]);
    submitForm(destinationCheckout($product)->set('destination.region', '16')->set('destination.city', 'Казань'))->assertHasNoErrors();
    $order = Order::query()->sole()->load('items');

    expect((new OrderPlacedCustomerMail($order))->render())->toContain(__('delivery.checkout.manager_price'));

    OrderDelivery::query()->toBase()->update(['price_confirmed' => true]);
    expect((new OrderPlacedCustomerMail($order->fresh()->load('items')))->render())->not->toContain(__('delivery.checkout.manager_price'));
});

it('asks to confirm another term at the same price (DZ-08)', function (): void {
    $product = zonesCheckout();
    $component = destinationCheckout($product);
    app(ZoneSaver::class)->save(DeliveryZone::query()->sole(), ['name' => 'Область', 'places' => [['type' => 'region', 'region_code' => '63', 'value' => '']],
        'rates' => [['method_code' => 'zones', 'weight_to' => '5', 'price' => '300', 'days_min' => 5, 'days_max' => 7]]], User::factory()->admin()->create());

    submitForm($component)->assertHasErrors(['form'])->assertSee('Срок доставки изменился');
    expect(Order::query()->count())->toBe(0);

    submitForm($component)->assertHasNoErrors();
    expect(Order::query()->sole()->delivery_price)->toBe('300.00');
});

it('sends a page opened before the zones were switched on to the checkout again (DZ-03)', function (): void {
    $product = zonesCheckout();
    $component = fillCheckout(livewireWithCart(CheckoutForm::class, cartWith($product)), 'zones', ['address' => 'ул. Ленина, 1']);

    submitForm($component)->assertRedirect(route('checkout'));
    expect(Order::query()->count())->toBe(0);
});
