<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/tracking.php';

use App\Enums\OrderStatus;
use App\Events\OrderChangedForReports;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Exceptions\TrackingRequiredException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderChange;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Orders\OrderQuery;
use App\Services\Orders\OrderService;
use App\Services\Orders\ShippingCarriers;
use App\Services\Orders\TrackingData;
use App\Services\Orders\TrackingLink;
use App\Settings\OrderDeskSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('is off by default: nothing is written, the status change works as before (TR-01)', function (): void {
    expect(app(OrderDeskSettings::class)->tracking_enabled)->toBeFalse();
    $order = confirmedOrder();

    ship($order, cdek());

    expect($order->status)->toBe(OrderStatus::Shipped)
        ->and($order->tracking_number)->toBeNull()
        ->and(fn () => setTracking($order, cdek()))->toThrow(AuthorizationException::class)
        ->and(app(TrackingLink::class)->for($order->forceFill(['tracking_number' => 'ABCD1234', 'shipping_carrier' => 'cdek'])))->toBeNull();
});

it('has the five default services (TR-02)', function (): void {
    $carriers = collect(app(OrderDeskSettings::class)->shipping_carriers);

    expect($carriers->pluck('code')->all())->toBe(['cdek', 'pochta', 'boxberry', 'yandex', 'other'])
        ->and($carriers->pluck('active')->all())->toBe([true, true, true, true, true])
        ->and($carriers->firstWhere('code', 'pochta')['url_template'])->toBe('https://www.pochta.ru/tracking#{track}')
        ->and($carriers->firstWhere('code', 'yandex')['url_template'])->toBeNull();
});

it('accepts only a safe template (TR-03)', function (string $template, bool $valid): void {
    expect(ShippingCarriers::templateError($template) === null)->toBe($valid);
})->with([
    ['https://example.com/t?id={track}', true],
    ['https://example.com/track/{track}', true],
    ['https://example.com/tracking#{track}', true],
    ['http://example.com/t?id={track}', false],
    ['javascript:{track}', false],
    ['https://example.com/t', false],
    ['https://example.com/{track}/{track}', false],
    ['https://example.com/t?id={track}&a= b', false],
    ['https://example.com/t?id="{track}', false],
    ['https://example.com/t?id=<{track}>', false],
    ['https://{track}.example.com/', false],
    ['https://example.com{track}', false],
    ['https://user@example.com/{track}', false],
]);

it('rejects a number that is not 4 to 64 latin letters, digits or hyphens, after removing spaces (TR-03)', function (string $number, ?string $stored): void {
    tracking();
    $order = confirmedOrder();

    if ($stored === null) {
        expect(fn () => setTracking($order, cdek($number)))->toThrow(SalesException::class);
        expect($order->refresh()->tracking_number)->toBeNull();

        return;
    }

    expect(setTracking($order, cdek($number))->tracking_number)->toBe($stored);
})->with([
    ['ab 12 ', 'ab12'],
    ['1403-AB-12', '1403-AB-12'],
    ['abc', null],
    [str_repeat('1', 65), null],
    ['https://evil.example/x', null],
    ['<script>alert(1)</script>', null],
    ['12"34', null],
    ['трек1234', null],
]);

it('builds the link by the template, else from the typed https address, else none (TR-03)', function (): void {
    tracking();
    $order = confirmedOrder();
    $link = app(TrackingLink::class);

    expect($link->for(setTracking($order, cdek('RA-12345'))))->toBe('https://www.cdek.ru/ru/tracking?order_id=RA-12345');
    expect($link->fill('https://e.example/?t={track}', 'a b&c=d'))->toBe('https://e.example/?t=a%20b%26c%3Dd');

    $typed = setTracking($order, new TrackingData('yandex', 'YD123456', 'https://dostavka.example/t/1'));
    expect($link->for($typed))->toBe('https://dostavka.example/t/1')->and($typed->shipping_carrier_name)->toBe('Яндекс Доставка');

    expect($link->for(setTracking($order, new TrackingData('yandex', 'YD123456'))))->toBeNull();
    expect(fn () => setTracking($order, new TrackingData('yandex', 'YD123456', 'http://insecure.example/')))->toThrow(SalesException::class)
        ->and(fn () => setTracking($order, new TrackingData('yandex', 'YD123456', 'https://a.example/"><b>')))->toThrow(SalesException::class);

    // A template service ignores a typed address.
    expect(setTracking($order, new TrackingData('cdek', 'YD123456', 'https://dostavka.example/t/1'))->tracking_url)->toBeNull();
});

it('asks for service and number at «Отправлен» only when required (TR-05)', function (): void {
    tracking();
    expect(ship(confirmedOrder())->status)->toBe(OrderStatus::Shipped);

    tracking(['tracking_required' => true]);
    $order = confirmedOrder();

    expect(fn () => ship($order))->toThrow(TrackingRequiredException::class)
        ->and(fn () => ship($order, new TrackingData('cdek')))->toThrow(SalesException::class)
        ->and($order->refresh()->status)->toBe(OrderStatus::Confirmed)
        ->and(OrderChange::query()->where('order_id', $order->id)->count())->toBe(0);

    ship($order, cdek());
    expect($order->status)->toBe(OrderStatus::Shipped)->and($order->tracking_number)->toBe('RA123456789RU')->and($order->shipping_carrier_name)->toBe('СДЭК');

    // Entered in advance satisfies the rule.
    $early = confirmedOrder();
    setTracking($early, cdek());
    expect(ship($early)->status)->toBe(OrderStatus::Shipped);
});

it('saves in confirmed, ready and shipped with lock, version and change log; completed is read-only (TR-05)', function (): void {
    tracking();
    Event::fake([OrderChangedForReports::class]);
    $order = confirmedOrder();
    $version = (int) $order->version;

    setTracking($order, cdek('AAAA1111'));
    expect((int) $order->refresh()->version)->toBe($version + 1)
        ->and(fn () => app(OrderService::class)->setTracking($order->id, $version, cdek('BBBB2222'), editAdmin()))->toThrow(ConcurrentEditException::class);

    // The same values again change nothing.
    setTracking($order, cdek('AAAA1111'));
    expect((int) $order->refresh()->version)->toBe($version + 1);

    setTracking($order, cdek('BBBB2222'));
    $change = OrderChange::query()->where('order_id', $order->id)->where('field', 'tracking_number')->latest('id')->first();
    expect($change->kind->value)->toBe('delivery')->and($change->old_value)->toBe('AAAA1111')->and($change->new_value)->toBe('BBBB2222');

    setTracking($order, new TrackingData);
    expect($order->refresh()->tracking_number)->toBeNull()->and($order->shipping_carrier)->toBeNull();

    Event::assertDispatched(OrderChangedForReports::class);

    ship($order, cdek());
    app(OrderService::class)->changeStatus($order, OrderStatus::Completed, editAdmin());
    expect(fn () => setTracking($order, cdek('CCCC3333')))->toThrow(SalesException::class)
        ->and(fn () => setTracking(paidOrder(), cdek()))->toThrow(SalesException::class)
        ->and(fn () => app(OrderService::class)->setTracking($order->id, (int) $order->refresh()->version, cdek(), staffWith(['orders.view'])))->toThrow(AuthorizationException::class);
});

it('keeps a switched-off service on old orders and offers it to nobody else (TR-02)', function (): void {
    tracking();
    $order = confirmedOrder();
    setTracking($order, cdek());

    $desk = app(OrderDeskSettings::class);
    $carriers = $desk->shipping_carriers;
    $carriers[0]['active'] = false;
    $desk->shipping_carriers = $carriers;
    $desk->save();

    expect(app(TrackingLink::class)->for($order->refresh()))->toContain('cdek.ru')
        ->and(setTracking($order, cdek('NEW12345'))->tracking_number)->toBe('NEW12345')
        ->and(app(ShippingCarriers::class)->options())->not->toHaveKey('cdek')
        ->and(app(ShippingCarriers::class)->options('cdek'))->toHaveKey('cdek')
        ->and(fn () => setTracking(confirmedOrder(), cdek()))->toThrow(SalesException::class);
});

it('finds an order by the exact number only while the feature is on (TR-04, TR-07)', function (): void {
    tracking();
    $order = confirmedOrder();
    setTracking($order, cdek('ZZ998877AA'));
    $other = paidOrder();
    $search = fn (string $term) => OrderQuery::apply(Order::query(), ['search' => $term])->pluck('orders.id')->all();

    expect($search('ZZ998877AA'))->toBe([$order->id])
        ->and($search('ZZ 998877 AA'))->toBe([$order->id])
        ->and($search('ZZ99887'))->toBe([])
        ->and(OrderQuery::apply(Order::query(), ['has_tracking' => 'yes'])->pluck('orders.id')->all())->toBe([$order->id])
        ->and(OrderQuery::apply(Order::query(), ['has_tracking' => 'no'])->pluck('orders.id')->all())->toBe([$other->id]);

    desk(['tracking_enabled' => false]);
    expect($search('ZZ998877AA'))->toBe([]);
});

it('wipes number, address and their change log on anonymization and keeps the service (NF-85)', function (): void {
    tracking();
    $customer = Customer::factory()->create();
    $order = confirmedOrder();
    $order->forceFill(['customer_id' => $customer->id])->save();
    setTracking($order, new TrackingData('yandex', 'YD556677', 'https://dostavka.example/x'));

    app(CustomerAnonymizer::class)->anonymize($customer);

    $order->refresh();
    $values = OrderChange::query()->where('order_id', $order->id)->whereIn('field', ['tracking_number', 'tracking_url'])->get();
    expect($order->tracking_number)->toBeNull()->and($order->tracking_url)->toBeNull()
        ->and($order->shipping_carrier_name)->toBe('Яндекс Доставка')
        ->and($values)->toHaveCount(2)
        ->and($values->pluck('new_value')->filter())->toBeEmpty();
});

it('does not erase the number of a shipped order while it is required, but changes it (TR-05)', function (): void {
    tracking(['tracking_required' => true]);
    $order = ship(confirmedOrder(), cdek());

    expect(fn () => setTracking($order, new TrackingData))->toThrow(SalesException::class, __('order_desk.tracking.errors.erase_required'))
        ->and($order->refresh()->tracking_number)->toBe('RA123456789RU')
        ->and(setTracking($order, cdek('NEW12345'))->tracking_number)->toBe('NEW12345');

    // Before shipping, and with the setting off, it may be erased.
    $early = confirmedOrder();
    setTracking($early, cdek());
    expect(setTracking($early, new TrackingData)->tracking_number)->toBeNull();

    desk(['tracking_required' => false]);
    expect(setTracking($order, new TrackingData)->tracking_number)->toBeNull();
});
