<?php

declare(strict_types=1);

use App\Enums\CarrierAnswerStatus;
use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryPriceSource;
use App\Enums\DeliveryRequestOperation;
use App\Enums\OrderChannel;
use App\Enums\PromoType;
use App\Enums\QuoteMode;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\CheckoutDestinationForm;
use App\Models\Customer;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\PickupPoint;
use App\Models\Product;
use App\Models\PromoCode;
use App\Services\Delivery\CarrierConnection;
use App\Services\Delivery\CarrierQuotes;
use App\Services\Delivery\CarrierRule;
use App\Services\Delivery\CityDirectory;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryNotice;
use App\Services\Delivery\DeliveryPriceText;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\ParcelEstimator;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Support\ExternalAssets;
use App\Support\Money;
use App\Support\TelegramMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * DL-06…DL-12, PP-07…PP-09, PP-11, NF-129, NF-132: delivery services and pickup points at the checkout. Weight 1 kg,
 * Moscow to Samara: the test service asks 290 ₽ to a point and 440 ₽ to the door.
 */

beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
});

function carrierProduct(array $courier = [], array $pickup = []): Product
{
    carrierShop($courier, $pickup);

    return sellable(['weight_g' => 1000]);
}

function carrierCheckout(Product $product, string $delivery = 'door'): Testable
{
    $component = livewireWithCart(CheckoutDestinationForm::class, cartWith($product));
    fillCheckout($component, $delivery, ['address' => $delivery === 'door' ? 'ул. Ленина, 1' : '']);

    return $component->set('destination.region', '63')->set('destination.city', 'Самара');
}

function place(Testable $component): Testable
{
    resetFormGuard();
    Carbon::setTestNow(now()->addSeconds(5));

    return $component->call('submit');
}

function quoteRequests(): int
{
    return DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Quote->value)->count();
}

function samaraPoint(string $code = 'SMR-1'): PickupPoint
{
    return PickupPoint::query()->where('code', $code)->sole();
}

it('applies the price rules of a method in order (DL-07)', function (array $row, int $price, int $expected): void {
    $rule = CarrierRule::fromRow($row + ['carrier' => 'fake', 'carrier_service' => 'courier']);

    expect($rule?->apply($price))->toBe($expected);
})->with([
    'rounded up to 10 ₽ by default' => [[], 42_001, 43_000],
    'percent half up' => [['markup_percent' => 15, 'round_to' => 1], 33_333, 38_400],
    'negative surcharge never below zero' => [['surcharge' => -90_000], 42_000, 0],
    'floor' => [['price_min' => 50_000], 42_000, 50_000],
    'ceiling' => [['price_max' => 30_000], 42_000, 30_000],
    'minus 100 percent' => [['markup_percent' => -100], 42_000, 0],
    'rounding to 50' => [['round_to' => 50, 'surcharge' => 100], 40_000, 45_000],
    'rounding to 100' => [['round_to' => 100], 40_001, 50_000],
]);

it('shows the price and term of a service, asks once and places the order without asking again (DL-08, DL-11, DL-12)', function (): void {
    $product = carrierProduct();
    $component = carrierCheckout($product)
        ->assertSee('440')
        ->assertSee('3–5 дней')
        ->assertSee('Данные для доставки будут переданы службе доставки «Тестовая служба»');

    expect(quoteRequests())->toBe(1);
    $component->set('delivery', 'door')->set('payment', $component->get('payment'));
    expect(quoteRequests())->toBe(1);

    // The service is down from now on: the submit takes the stored offer.
    config(['shop.fake_carrier' => ['quote' => 'timeout']]);
    place($component)->assertHasNoErrors();

    $order = Order::query()->sole();
    $delivery = $order->delivery;

    expect(quoteRequests())->toBe(1)
        ->and($order->delivery_price)->toBe('440.00')
        ->and($delivery?->carrier)->toBe(CarrierCode::Fake)
        ->and($delivery->service)->toBe(CarrierService::Courier)
        ->and($delivery->tariff_code)->toBe('FAKE-DOOR')
        ->and($delivery->carrier_price)->toBe('440.00')
        ->and($delivery->carrier_city_code)->toBe('FC-63')
        ->and($delivery->price_source)->toBe(DeliveryPriceSource::Carrier)
        ->and($delivery->price_confirmed)->toBeTrue()
        ->and($delivery->days_min)->toBe(3);
});

it('never loses the order: stale answer, then the fallback price, then the manager (DL-09, PV-05)', function (string $failure): void {
    $product = carrierProduct(['fallback_price' => 50_000, 'fallback_term' => 'до недели']);
    config(['shop.fake_carrier' => ['quote' => $failure]]);

    $component = carrierCheckout($product)->assertSee('500')->assertSee('до недели')->assertSee('Стоимость предварительная');
    place($component)->assertHasNoErrors();

    $delivery = Order::query()->sole()->delivery;

    expect($delivery?->price_source)->toBe(DeliveryPriceSource::Fallback)
        ->and($delivery->price_confirmed)->toBeFalse()
        ->and(Order::query()->sole()->delivery_price)->toBe('500.00');
})->with(['timeout', 'network', 'server', 'auth', 'limit']);

it('keeps the last answer for a week and uses it when the service fails (DL-09)', function (): void {
    $product = carrierProduct();
    carrierCheckout($product)->assertSee('440');

    $this->travel(7)->hours();
    config(['shop.fake_carrier' => ['quote' => 'server']]);
    $component = carrierCheckout($product)->assertSee('440')->assertSee('Стоимость предварительная');
    place($component)->assertHasNoErrors();

    expect(Order::query()->sole()->delivery?->price_source)->toBe(DeliveryPriceSource::CarrierCached);
});

it('says the manager will price it when there is no fallback price', function (): void {
    $product = carrierProduct();
    config(['shop.fake_carrier' => ['quote' => 'server']]);

    $component = carrierCheckout($product)->assertSee('Стоимость доставки рассчитает менеджер');
    place($component)->assertHasNoErrors();

    $order = Order::query()->sole();

    expect($order->delivery_price)->toBe('0.00')
        ->and($order->delivery?->price_source)->toBe(DeliveryPriceSource::Manager)
        ->and($order->delivery->price_confirmed)->toBeFalse();
});

it('creates no order at a fallback when nothing is stored: it quotes again and asks to confirm (DL-11, DZ-08)', function (): void {
    $product = carrierProduct(['fallback_price' => 50_000]);
    $component = carrierCheckout($product)->assertSee('440');

    // The offer and the cache are gone while the service works: the fallback would be a discount or a surcharge.
    cache()->flush();
    $before = quoteRequests();
    place($component)->assertHasErrors('form')->assertSee('нужно рассчитать заново')->assertSee('440')->assertDontSee(Money::format(50_000));

    expect(quoteRequests())->toBe($before + 1)->and(Order::query()->count())->toBe(0);

    place($component)->assertHasNoErrors();
    $order = Order::query()->sole();
    expect($order->delivery_price)->toBe('440.00')->and($order->delivery?->price_source)->toBe(DeliveryPriceSource::Carrier)
        ->and(quoteRequests())->toBe($before + 1);
});

it('asks to confirm when the address arrives together with the submit (a batched request)', function (): void {
    $product = carrierProduct(['fallback_price' => 50_000]);
    $component = livewireWithCart(CheckoutDestinationForm::class, cartWith($product));
    fillCheckout($component, 'door', ['address' => 'ул. Ленина, 1']);
    resetFormGuard();
    Carbon::setTestNow(now()->addSeconds(5));

    $component->update(
        calls: [['method' => 'submit', 'params' => [], 'path' => '']],
        updates: ['destination.region' => '63', 'destination.city' => 'Самара'],
    );

    $component->assertHasErrors('form')->assertSee('440')->assertDontSee(Money::format(50_000));
    expect(Order::query()->count())->toBe(0)->and(quoteRequests())->toBe(1);

    place($component)->assertHasNoErrors();
    expect(Order::query()->sole()->delivery_price)->toBe('440.00')->and(quoteRequests())->toBe(1);
});

it('gives no fallback to a buyer over the limit of calculations and places no order until it is priced', function (): void {
    $product = carrierProduct(['fallback_price' => 100]);
    $component = carrierCheckout($product);

    // Cities the cache does not know, until the visitor's limit of the minute is used up.
    $component->set('destination.postal', '443000');

    foreach (range(1, CarrierQuotes::REQUESTS_PER_MINUTE) as $i) {
        $component->set('destination.city', 'Посёлок '.$i)->set('delivery', 'door');
    }

    $component->set('destination.city', 'Новоград')->assertSee('Стоимость уточняется, повторите через минуту');
    $before = quoteRequests();
    place($component);
    expect(Order::query()->count())->toBe(0)->and(quoteRequests())->toBe($before);

    $this->travel(61)->seconds();
    $component->set('delivery', 'door')->call('$refresh');
    place($component)->assertHasNoErrors();

    expect(Order::query()->sole()->delivery?->price_source)->toBe(DeliveryPriceSource::Carrier)
        ->and((float) Order::query()->sole()->delivery_price)->toBeGreaterThan(1);
});

it('asks the service before «бесплатно от» or a free delivery code may price an order (DL-11)', function (string $case, string $answer): void {
    $product = carrierProduct($case === 'free from' ? ['free_from' => 50_000] : []);
    $cart = cartWith($product);

    if ($case === 'code') {
        PromoCode::factory()->create(['code' => 'DOSTAVKA', 'type' => PromoType::FreeDelivery]);
        $cart->forceFill(['promo_code' => 'DOSTAVKA', 'promo_applied_manually' => true])->save();
    }

    config(['shop.fake_carrier' => $answer === 'refuses' ? ['quote' => 'refusal'] : []]);
    $component = livewireWithCart(CheckoutDestinationForm::class, $cart);
    fillCheckout($component, 'door', ['address' => 'ул. Ленина, 1']);
    resetFormGuard();
    Carbon::setTestNow(now()->addSeconds(5));

    // The address arrives with the submit: nothing was asked yet.
    $component->update(
        calls: [['method' => 'submit', 'params' => [], 'path' => '']],
        updates: ['destination.region' => '63', 'destination.city' => 'Самара'],
    );

    $component->assertHasErrors('form');
    expect(Order::query()->count())->toBe(0)->and(quoteRequests())->toBe(1);

    if ($answer === 'refuses') {
        $component->assertDontSee('Служба, курьер');

        return;
    }

    place($component)->assertHasNoErrors();
    $order = Order::query()->sole();

    expect($order->delivery_price)->toBe('0.00')->and($order->delivery?->price_source)->toBe(DeliveryPriceSource::Free)
        ->and($order->delivery->tariff_code)->toBe('FAKE-DOOR')->and(quoteRequests())->toBe(1);
})->with(['free from', 'code'])->with(['serves', 'refuses']);

it('does not remember a city without points (PP-03)', function (): void {
    carrierShop();
    $cities = app(CityDirectory::class);
    $count = function (string $city) use ($cities): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $cities->carriersOf('63', $city);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect([$count('выдуманный'), $count('выдуманный')])->toBe([1, 1])
        ->and([$count('самара'), $count('самара')])->toBe([1, 0]);
});

it('asks for the index of a post method and prices it with one (DL-06)', function (): void {
    $product = carrierProduct();
    sales(['delivery_methods' => [carrierRow('mail', 'Почта службы', 'post')], 'min_order_amount' => 0]);
    $component = carrierCheckout($product, 'mail')->assertSee('Почта службы')->assertSee('Укажите индекс');

    $component->set('destination.postal', '443000')->assertDontSee('Укажите индекс')->assertSee(Money::format(24_000));
});

it('grows the list of points by portions only, up to ten (PP-07)', function (): void {
    $product = carrierProduct();
    $component = carrierCheckout($product, 'pvz');

    expect(fn () => $component->set('pointLimit', 500))->toThrow(CannotUpdateLockedPropertyException::class);

    foreach (range(1, 15) as $i) {
        $component->call('showMorePoints');
    }

    $component->assertSet('pointLimit', PickupPointSearch::MAX_LIMIT);
});

it('makes no query for a calculation answered by the cache, whatever the spelling of the city (NF-129)', function (): void {
    carrierShop();
    $quotes = app(CarrierQuotes::class);
    $parcel = new Parcel(1000, 200, 150, 100, false);
    $ask = fn (string $city) => $quotes->for([CarrierCode::Fake], Destination::make('63', $city), $parcel, 100_000, QuoteMode::Storefront);
    $ask('Самара');
    $before = quoteRequests();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $answer = $ask('  г. САМАРА ');
    DB::disableQueryLog();

    expect($answer['fake']->status)->toBe(CarrierAnswerStatus::Fresh)->and(DB::getQueryLog())->toBe([])->and(quoteRequests())->toBe($before);
});

it('keeps the map host off every other storefront page (PP-08, NF-131)', function (): void {
    $product = carrierProduct();
    deliverySettings(['pickup_map_enabled' => true, 'pickup_map_key' => 'map-key-123', 'policy_updated' => true]);
    $cart = cartWith($product);

    $pages = ['/', '/catalog', route('catalog.category', $product->category->slug), route('product.show', $product->slug), '/cart', '/search?q=a', '/checkout'];

    foreach ($pages as $page) {
        $html = (string) $this->withCookie('cart', $cart->token)->get($page)->assertOk()->getContent();

        expect($html)->not->toContain(ExternalAssets::PICKUP_MAP_HOST)->not->toContain('map-key-123');
    }

    signInCustomer($this, Customer::factory()->create());

    foreach (['/account/profile', route('customer.addresses'), route('customer.orders')] as $page) {
        expect((string) $this->get($page)->assertOk()->getContent())->not->toContain(ExternalAssets::PICKUP_MAP_HOST);
    }
});

it('takes a pickup point in Telegram mode too (PP-11, PP-12)', function (): void {
    $product = carrierProduct();
    session()->put(TelegramMode::SESSION_KEY, true);
    session()->put('channel', 'telegram');
    $point = samaraPoint('SMR-2');

    $component = carrierCheckout($product, 'pvz')->assertSee('data-tg-checkout', false)->assertSee('data-pickup-point="'.$point->id.'"', false);
    place($component->set('pickupPointId', (string) $point->id))->assertHasNoErrors();

    expect(Order::query()->sole()->delivery?->pickup_point_code)->toBe('SMR-2')
        ->and(Order::query()->sole()->channel)->toBe(OrderChannel::Telegram);
});

it('hides a method on a refusal of the service (DL-03)', function (): void {
    $product = carrierProduct();
    config(['shop.fake_carrier' => ['quote' => 'refusal']]);

    carrierCheckout($product)->assertDontSee('Служба, курьер')->assertSee('Самовывоз');
});

it('refuses a too heavy parcel and asks for the index of a post method', function (): void {
    $product = carrierProduct();
    deliverySettings(['fake_config' => ['max_weight_g' => 500, 'origin_region' => '77']]);
    app(CarrierConnection::class)->check(CarrierCode::Fake, 1);

    carrierCheckout($product)->assertSee('Вес заказа больше допустимого');
});

it('offers nothing of a switched off service and accepts nothing of it (DL-01)', function (): void {
    $product = carrierProduct();
    deliverySettings(['fake_enabled' => false]);

    Livewire::test(CheckoutDestinationForm::class)->assertDontSee('Служба, курьер');

    expect(fn () => app(OrderService::class)->createFromCart(cartWith($product), new CheckoutData('Иван', '+79990001122', null, 'door', 'ул. 1', 'nalicnymi-pri-polucenii', null, true, '127.0.0.1')))
        ->toThrow(SalesException::class);
});

it('lists the points of the city, searches them and takes the chosen one into the order (PP-07, PP-09)', function (): void {
    $product = carrierProduct();
    $customerPoint = samaraPoint('SMR-2');

    $component = carrierCheckout($product, 'pvz')
        ->assertSee('290')
        ->assertSee('Пункт на Ленина')
        ->set('pointSearch', 'НОВО садовая')
        ->assertSee('Пункт на Ново-Садовой')
        ->assertDontSee('Пункт на Ленина');

    place($component)->assertHasErrors('pickupPointId');

    $component->set('pickupPointId', (string) $customerPoint->id)->assertSee('Пункт выдачи: Пункт на Ново-Садовой');
    place($component)->assertHasNoErrors();

    $order = Order::query()->sole();

    expect($order->delivery_address)->toBe('Пункт выдачи Тестовая служба: Самара, ул. Ново-Садовая, 160')
        ->and($order->delivery?->pickup_point_id)->toBe($customerPoint->id)
        ->and($order->delivery->pickup_point_code)->toBe('SMR-2')
        ->and($order->delivery->pickup_point['work_time'])->toBe('Ежедневно 10:00–20:00');

    // PP-09: the snapshot outlives the point.
    $customerPoint->delete();
    expect($order->delivery->refresh()->pickup_point_id)->toBeNull()->and($order->delivery->pickup_point['address'])->toBe('ул. Ново-Садовая, 160');
});

it('refuses a point of another city, an inactive, a hidden and a too small one (PP-09)', function (string $case): void {
    $product = carrierProduct();
    $point = match ($case) {
        'city' => samaraPoint('KZN-1'),
        'inactive' => tap(samaraPoint(), fn (PickupPoint $p) => $p->forceFill(['is_active' => false])->save()),
        'hidden' => tap(samaraPoint(), fn (PickupPoint $p) => $p->forceFill(['hidden_by_staff' => true])->save()),
        'small' => tap(samaraPoint(), fn (PickupPoint $p) => $p->forceFill(['max_weight_g' => 500])->save()),
    };
    $destination = Destination::make('63', 'Самара');

    expect(fn () => app(OrderService::class)->createFromCart(cartWith($product), new CheckoutData('Иван', '+79990001122', null, 'pvz', null, 'nalicnymi-pri-polucenii', null, true, '127.0.0.1', destination: $destination, shownDeliveryPrice: 29_000, pickupPointId: $point->id)))
        ->toThrow(SalesException::class, 'Пункт выдачи недоступен');
    expect(Order::query()->count())->toBe(0);
})->with(['city', 'inactive', 'hidden', 'small']);

it('does not list a pickup method in a city without points, and drops the choice when the city changes', function (): void {
    $product = carrierProduct();
    $component = carrierCheckout($product, 'pvz')->set('pickupPointId', (string) samaraPoint()->id);

    $component->set('destination.region', '16')->set('destination.city', 'Казань')->assertSet('pickupPointId', '');
    $component->set('destination.region', '63')->set('destination.city', 'Тольятти')->assertDontSee('Служба, пункт выдачи');
});

it('remembers the point of a signed-in customer and offers it first (PP-11)', function (): void {
    $product = carrierProduct();
    $customer = Customer::factory()->create();
    request()->setLaravelSession(app('session.store'));
    $this->actingAs($customer, 'customer');
    app()->forgetScopedInstances();
    $point = samaraPoint('SMR-3');
    $destination = Destination::make('63', 'Самара');
    app(CarrierQuotes::class)->for([CarrierCode::Fake], $destination, app(ParcelEstimator::class)->estimate([['product' => $product, 'variant' => null, 'qty' => 1]]), 100_000, QuoteMode::Storefront);

    $order = app(OrderService::class)->createFromCart(cartWith($product), new CheckoutData('Иван', '+79990001122', null, 'pvz', null, 'nalicnymi-pri-polucenii', null, true, '127.0.0.1', destination: $destination, shownDeliveryPrice: 29_000, pickupPointId: $point->id));

    expect($order->delivery?->pickup_point_id)->toBe($point->id)->and($customer->refresh()->last_pickup_point_id)->toBe($point->id)
        ->and(app(PickupPointSearch::class)->list(CarrierCode::Fake, $destination, preferred: $point->id)['points']->first()?->id)->toBe($point->id);
});

it('suggests cities of the region from the points (PP-03)', function (): void {
    $product = carrierProduct();

    carrierCheckout($product)->set('cityQuery', 'сам')->assertSee('<option value="Самара">', false);
});

it('puts the script of the map on the page only after the button, and the points route answers only then (PP-08, NF-131)', function (): void {
    $product = carrierProduct();
    deliverySettings(['pickup_map_enabled' => true, 'pickup_map_key' => 'map-key-123', 'policy_updated' => true]);
    $route = route('checkout.pickup-points', ['method' => 'pvz', 'region' => '63', 'city' => 'Самара']);

    $this->getJson($route)->assertNotFound();

    $component = carrierCheckout($product, 'pvz');

    expect($component->html())->not->toContain(ExternalAssets::PICKUP_MAP_HOST)->not->toContain('map-key-123')->toContain('data-pickup-map-open');

    $component->call('openPickupMap');

    expect($component->html())->toContain(ExternalAssets::PICKUP_MAP_HOST);

    $this->getJson($route)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertJsonCount(4, 'points');

    deliverySettings(['pickup_map_enabled' => false]);
    $this->getJson($route)->assertNotFound();
});

it('limits the points route to 30 requests a minute', function (): void {
    carrierShop();
    deliverySettings(['pickup_map_enabled' => true, 'pickup_map_key' => 'map-key-123', 'policy_updated' => true]);
    // One session: the cookie keeps its identifier between the requests.
    $this->withCredentials()->withCookie((string) config('session.cookie'), str_repeat('a', 40));
    $route = route('checkout.pickup-points', ['method' => 'pvz', 'region' => '63', 'city' => 'Самара']);

    foreach (range(1, 30) as $i) {
        $this->withSession([ExternalAssets::MAP_SESSION_KEY => 1])->getJson($route)->assertOk();
    }

    $this->withSession([ExternalAssets::MAP_SESSION_KEY => 1])->getJson($route)->assertStatus(429);
});

it('keeps the number of queries of the checkout with services bounded (NF-129)', function (): void {
    $product = carrierProduct();
    $component = carrierCheckout($product, 'pvz');
    $count = function (Closure $action): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };

    $queries = $count(fn () => $component->set('pointSearch', 'ленина'));
    $points = array_filter($queries, fn (string $q): bool => str_contains($q, '"pickup_points"') || str_contains($q, '`pickup_points`'));

    // The list only: whether the city has points comes from the cache.
    expect($points)->toHaveCount(1)->and($queries)->not->toContain(fn (string $q): bool => str_contains($q, 'delivery_requests'));

    foreach (range(1, 30) as $i) {
        PickupPoint::factory()->create(['carrier' => CarrierCode::Fake, 'region_code' => '63', 'city' => 'Самара', 'city_key' => 'самара', 'address' => 'ул. Ленина, '.(100 + $i), 'address_key' => 'ул ленина '.(100 + $i)]);
    }

    $again = $count(fn () => $component->set('pointSearch', 'ул'));

    expect(count($again))->toBeLessThanOrEqual(count($queries));
    $component->assertSee('Показать ещё');
});

it('shows the weight of the order money in the summary', function (): void {
    $product = carrierProduct();

    carrierCheckout($product)->assertSee(Money::format(44_000));
});

it('says «рассчитает менеджер», not «Бесплатно», for an order the manager still prices, and offers the address fields', function (): void {
    $product = carrierProduct();
    config(['shop.fake_carrier' => ['quote' => 'server']]);
    place(carrierCheckout($product))->assertHasNoErrors();
    $order = Order::query()->sole();

    expect(DeliveryPriceText::for($order))->toContain('менеджер')
        ->and(app(DeliveryNotice::class)->preliminary($order))->toBeTrue()
        ->and(app(DeliveryFeatures::class)->addressPriced())->toBeTrue();
});
