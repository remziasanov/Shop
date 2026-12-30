<?php

declare(strict_types=1);

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Enums\QuoteMode;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Exceptions\CarrierUnsupported;
use App\Models\DeliveryRequest;
use App\Models\User;
use App\Services\Delivery\Carriers\CarrierBreaker;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierDriver;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\CarrierConfig;
use App\Services\Delivery\Carriers\Data\CarrierQuote;
use App\Services\Delivery\Carriers\Data\Place;
use App\Services\Delivery\Carriers\Data\PointsCursor;
use App\Services\Delivery\Carriers\Data\QuoteRequest;
use App\Services\Delivery\Carriers\FakeCarrierDriver;
use App\Services\Delivery\SecretScrubber;
use App\Services\Users\PermissionService;
use App\Support\AtomicRateLimiter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordedCarrierDriver;

/*
 * DL-02, DL-03, DL-10, DL-15, NF-131, NF-137: the contract every driver goes through, over the test service and over an
 * HTTP driver with recorded answers.
 */

function quoteRequest(): QuoteRequest
{
    return new QuoteRequest(new Place('77', 'Москва'), new Place('63', 'Самара', '443000'), 1500, 300, 200, 100, 200_000);
}

/** Registers the recorded driver as СДЭК (and, asked, as Яндекс) with its key. */
function recordedCarriers(string $url = 'https://api.recorded.test', bool $second = false): CarrierManager
{
    $manager = app(CarrierManager::class);
    $manager->extend(CarrierCode::Cdek, fn (): RecordedCarrierDriver => new RecordedCarrierDriver(CarrierCode::Cdek, $url));
    deliverySettings(['cdek_secrets' => ['token' => 'test-key-1234']]);

    if ($second) {
        $manager->extend(CarrierCode::Yandex, fn (): RecordedCarrierDriver => new RecordedCarrierDriver(CarrierCode::Yandex, $url));
    }

    return $manager;
}

function quoteFrom(CarrierCode $code, QuoteMode $mode = QuoteMode::Storefront): mixed
{
    return app(CarrierClient::class)->send($code, app(CarrierManager::class)->driver($code)->quoteCall(quoteRequest()), DeliveryRequestOperation::Quote, $mode);
}

dataset('drivers', [
    'test service' => [fn (): CarrierDriver => new FakeCarrierDriver],
    'recorded answers' => [fn (): CarrierDriver => new RecordedCarrierDriver],
]);

it('answers a calculation in kopecks and keeps the host list to https hosts', function (CarrierDriver $driver): void {
    $manager = app(CarrierManager::class);
    $manager->extend($driver->code(), fn (): CarrierDriver => $driver);
    fakeRecorded('recorded', ['quote_ok']);

    expect($driver->capabilities()->quote)->toBeTrue();
    $quotes = quoteFrom($driver->code());

    expect($quotes)->not->toBeEmpty()->each->toBeInstanceOf(CarrierQuote::class);

    foreach ($quotes as $quote) {
        expect($quote->price)->toBeGreaterThan(0)->and($quote->service)->toBeInstanceOf(CarrierService::class);
    }

    foreach ($driver->hosts(new CarrierConfig) as $host) {
        expect($host)->toMatch('/^[a-z0-9.\-]+$/');
    }

    if (! $driver->capabilities()->pickupPoints) {
        expect(fn () => $driver->pointsCall(new PointsCursor))->toThrow(CarrierUnsupported::class);
    }
})->with('drivers');

it('sends only places, weight, size and value, without redirects (NF-132)', function (): void {
    recordedCarriers();
    fakeRecorded('recorded', ['quote_ok']);
    quoteFrom(CarrierCode::Cdek);

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return array_keys($query) === ['to', 'index', 'weight', 'size', 'value'] && $request->hasHeader('Authorization', 'Bearer test-key-1234');
    });
    Http::assertSentCount(1);
});

it('tells a failure from a refusal and journals both without contents (DL-03, DL-14)', function (string $record, string $class, ?DeliveryFailureKind $kind, DeliveryRequestOutcome $outcome): void {
    recordedCarriers();
    fakeRecorded('recorded', [$record]);

    try {
        quoteFrom(CarrierCode::Cdek);
        $thrown = null;
    } catch (CarrierFailure|CarrierRefusal $e) {
        $thrown = $e;
    }

    $row = DeliveryRequest::query()->sole();

    expect($thrown)->toBeInstanceOf($class)
        ->and($thrown->getMessage())->not->toContain('test-key-1234')
        ->and($row->outcome)->toBe($outcome)
        ->and($row->failure_kind)->toBe($kind)
        ->and(array_keys($row->getAttributes()))->not->toContain('body', 'url');
})->with([
    'refusal' => ['quote_refused', CarrierRefusal::class, null, DeliveryRequestOutcome::Refusal],
    '5xx' => ['quote_down', CarrierFailure::class, DeliveryFailureKind::ServerError, DeliveryRequestOutcome::Failure],
    'unreadable' => ['quote_broken', CarrierFailure::class, DeliveryFailureKind::Parse, DeliveryRequestOutcome::Failure],
    'redirect' => ['quote_redirect', CarrierFailure::class, DeliveryFailureKind::Parse, DeliveryRequestOutcome::Failure],
]);

it('never calls a host the driver does not list, nor plain http (SSRF, NF-131)', function (string $url): void {
    recordedCarriers($url);
    Http::fake();

    expect(fn () => quoteFrom(CarrierCode::Cdek))->toThrow(CarrierFailure::class);
    Http::assertNothingSent();
})->with(['https://169.254.169.254', 'http://api.recorded.test', 'https://api.recorded.test.evil.test', 'https://user@api.recorded.test', 'https://api.recorded.test:8443']);

it('asks two services in one pool', function (): void {
    $manager = recordedCarriers(second: true);
    fakeRecorded('recorded', ['quote_ok']);

    $answers = app(CarrierClient::class)->pool([
        'cdek' => $manager->driver(CarrierCode::Cdek)->quoteCall(quoteRequest()),
        'yandex' => $manager->driver(CarrierCode::Yandex)->quoteCall(quoteRequest()),
    ], DeliveryRequestOperation::Quote, QuoteMode::Storefront);

    expect($answers)->toHaveKeys(['cdek', 'yandex'])->and($answers['yandex'][0]->price)->toBe(45_000)
        ->and(DeliveryRequest::query()->count())->toBe(2);
    Http::assertSentCount(2);
});

it('pauses a service after five failures, tries once after ten minutes and tells the staff once (DL-10)', function (): void {
    $admin = User::factory()->admin()->create();
    app(PermissionService::class);
    recordedCarriers();
    fakeRecorded('recorded', ['quote_down']);
    $ask = function (): void {
        try {
            quoteFrom(CarrierCode::Cdek);
        } catch (CarrierFailure) {
        }
    };

    foreach (range(1, 7) as $i) {
        $ask();
    }

    Http::assertSentCount(5);
    expect(app(CarrierBreaker::class)->openUntil(CarrierCode::Cdek))->not->toBeNull()
        // One row for the pause, however many pages were refused.
        ->and(DeliveryRequest::query()->where('outcome', DeliveryRequestOutcome::Breaker->value)->count())->toBe(1)
        ->and($admin->notifications()->count())->toBe(1);

    $this->travel(11)->minutes();
    $ask();
    $ask();

    // One trial after the pause; it failed, so the pause starts again.
    Http::assertSentCount(6);
});

it('refuses requests over the limit of the service without sending them (DL-10)', function (): void {
    recordedCarriers();
    deliverySettings(['cdek_config' => ['requests_per_minute' => 2]]);
    fakeRecorded('recorded', ['quote_ok']);

    quoteFrom(CarrierCode::Cdek);
    quoteFrom(CarrierCode::Cdek);

    expect(fn () => quoteFrom(CarrierCode::Cdek))->toThrow(CarrierFailure::class);
    Http::assertSentCount(2);
    expect(DeliveryRequest::query()->where('outcome', DeliveryRequestOutcome::Limited->value)->count())->toBe(1);
});

it('makes no request in the stored mode (DL-11)', function (): void {
    recordedCarriers();

    expect(fn () => quoteFrom(CarrierCode::Cdek, QuoteMode::Stored))->toThrow(LogicException::class);
});

it('scrubs keys, tokens and query strings', function (): void {
    $text = SecretScrubber::scrub('GET https://a.test/x?token=abc Bearer abcdefgh123 client_secret="s3cr3t" key-9999', ['key-9999']);

    expect($text)->not->toContain('abc')->not->toContain('s3cr3t')->not->toContain('key-9999');
});

it('does not create the test service on a real shop and has no driver for the real services (DL-15)', function (): void {
    $manager = app(CarrierManager::class);

    foreach ([CarrierCode::Cdek, CarrierCode::Pochta, CarrierCode::Boxberry, CarrierCode::Yandex] as $code) {
        expect($manager->implemented($code))->toBeFalse();
    }

    connectedCarriers();
    expect($manager->enabled(CarrierCode::Fake))->toBeTrue();

    app()->detectEnvironment(fn (): string => 'production');

    expect($manager->implemented(CarrierCode::Fake))->toBeFalse()
        ->and($manager->enabled(CarrierCode::Fake))->toBeFalse()
        ->and($manager->listed())->not->toContain(CarrierCode::Fake);
});

it('shows no key of a service in the text of a refusal it sends back (NF-131)', function (): void {
    recordedCarriers();
    fakeRecorded('recorded', ['quote_refused_leak']);

    try {
        quoteFrom(CarrierCode::Cdek);
        $message = '';
    } catch (CarrierRefusal $e) {
        $message = $e->getMessage();
    }

    // The parser did read the body, and what it took from it is scrubbed.
    expect($message)->toContain('refused')->toContain('***')->not->toContain('test-key-1234');
});

it('takes a too long answer by its header as a size failure (NF-128)', function (): void {
    recordedCarriers();
    Http::fake(['*' => Http::response('{}', 200, ['Content-Length' => (string) (CarrierClient::MAX_BYTES + 1)])]);

    expect(fn () => quoteFrom(CarrierCode::Cdek))->toThrow(CarrierFailure::class)
        ->and(DeliveryRequest::query()->sole()->failure_kind)->toBe(DeliveryFailureKind::Size);
});

it('asks for a token through the client once and keeps it encrypted (DL-02)', function (): void {
    connectedCarriers();
    $tokens = fn (): int => DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Token->value)->count();
    $manager = app(CarrierManager::class);
    $quote = fn () => app(CarrierClient::class)->send(CarrierCode::Fake, $manager->driver(CarrierCode::Fake)->quoteCall(quoteRequest()), DeliveryRequestOperation::Quote, QuoteMode::Storefront);
    cache()->flush();

    $quote();
    $quote();

    $stored = cache()->get('delivery:access:fake:'.$manager->fingerprint(CarrierCode::Fake));
    expect($tokens())->toBe(1)->and($stored)->toBeString()->not->toContain('fake-access-token');

    // Another key, another token; a service that gives none fails the call.
    deliverySettings(['fake_secrets' => ['token' => 'another-key']]);
    config(['shop.fake_carrier' => ['token' => 'auth']]);

    expect($quote)->toThrow(CarrierFailure::class)->and($tokens())->toBe(2)
        ->and(DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Quote->value)->count())->toBe(2);
});

it('does not take the trial after a pause for a call over the limit (DL-10)', function (): void {
    recordedCarriers();
    deliverySettings(['cdek_config' => ['requests_per_minute' => 1]]);
    fakeRecorded('recorded', ['quote_ok']);
    $breaker = app(CarrierBreaker::class);

    foreach (range(1, CarrierBreaker::THRESHOLD) as $i) {
        $breaker->failure(CarrierCode::Cdek);
    }

    $this->travel(11)->minutes();
    AtomicRateLimiter::hit('delivery:rate:cdek', 60);

    expect(fn () => quoteFrom(CarrierCode::Cdek))->toThrow(CarrierFailure::class)
        // The trial is still there for the next one.
        ->and($breaker->allows(CarrierCode::Cdek))->toBeTrue();
});

/** Two recorded drivers that need a token; `$seconds` is what each token answer takes of the application clock. */
function tokenCarriers(float $seconds): ArrayObject
{
    $manager = app(CarrierManager::class);

    foreach ([CarrierCode::Cdek, CarrierCode::Yandex] as $code) {
        $manager->extend($code, fn (): RecordedCarrierDriver => new RecordedCarrierDriver($code, needsToken: true));
    }

    $seen = new ArrayObject;
    test()->freezeTime();
    Http::fake(function (Request $request, array $options) use ($seen, $seconds) {
        $token = str_contains($request->url(), '/token/');
        $seen[] = [$token ? 'token' : 'quote', round((float) $options['timeout'], 2)];

        if ($token && str_ends_with($request->url(), '/cdek')) {
            Carbon::setTestNow(now()->addMilliseconds((int) ($seconds * 1000)));
        }

        return Http::response($token ? ['token' => 'issued'] : ['tariffs' => []]);
    });

    return $seen;
}

function askBoth(): array
{
    $manager = app(CarrierManager::class);

    return app(CarrierClient::class)->pool([
        'cdek' => $manager->driver(CarrierCode::Cdek)->quoteCall(quoteRequest()),
        'yandex' => $manager->driver(CarrierCode::Yandex)->quoteCall(quoteRequest()),
    ], DeliveryRequestOperation::Quote, QuoteMode::Storefront);
}

it('gives the quotes what the tokens of the buyer budget left, asking the tokens in one pool (DL-09)', function (float $spent, float $left): void {
    $seen = tokenCarriers($spent);

    askBoth();

    // Both tokens start together with the full limit; the calculations get the rest of the five seconds.
    expect($seen->getArrayCopy())->toBe([['token', 4.0], ['token', 4.0], ['quote', $left], ['quote', $left]]);
})->with([
    'quick' => [0.0, 4.0],
    'slow' => [3.0, 2.0],
    'almost spent: no floor of a second' => [4.5, 0.5],
]);

it('starts no request once the budget is spent and does not blame the service (DL-09, DL-10)', function (): void {
    $seen = tokenCarriers(5.0);

    $answers = askBoth();

    expect(array_column($seen->getArrayCopy(), 0))->toBe(['token', 'token'])
        ->and($answers['cdek'])->toBeInstanceOf(CarrierFailure::class)
        ->and($answers['cdek']->kind)->toBe(DeliveryFailureKind::Timeout)
        ->and($answers['cdek']->sent)->toBeFalse()
        ->and(DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Quote->value)->pluck('outcome')->all())
        ->toBe([DeliveryRequestOutcome::Limited, DeliveryRequestOutcome::Limited])
        ->and(cache()->get('delivery:breaker:cdek:count'))->toBeNull();
});

it('journals the order and the shipment a request is about (DL-14)', function (): void {
    shipmentShop();
    $order = courierOrder();
    $shipment = createShipment($order);
    $row = DeliveryRequest::query()->where('operation', DeliveryRequestOperation::Create->value)->sole();

    expect($row->order_id)->toBe($order->id)->and($row->shipment_id)->toBe($shipment->id);
});
