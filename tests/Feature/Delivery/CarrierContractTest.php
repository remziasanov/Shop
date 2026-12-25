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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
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
        ->and(DeliveryRequest::query()->where('outcome', DeliveryRequestOutcome::Breaker->value)->count())->toBe(2)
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

it('reaches delivery services only from the drivers\' namespace (DL-02)', function (): void {
    $outside = [];

    foreach (File::allFiles(app_path('Services/Delivery')) as $file) {
        if (! str_starts_with($file->getRelativePathname(), 'Carriers') && preg_match('/\bHttp::|curl_init|file_get_contents\(\s*[\'"]https?:/', $file->getContents()) === 1) {
            $outside[] = $file->getRelativePathname();
        }
    }

    expect($outside)->toBe([]);
});
