<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DriverStatus;
use App\Exceptions\CarrierRefusal;
use App\Exceptions\CarrierUnsupported;
use App\Services\Delivery\Carriers\CarrierCall;
use App\Services\Delivery\Carriers\CarrierCapabilities;
use App\Services\Delivery\Carriers\CarrierDriver;
use App\Services\Delivery\Carriers\CarrierHttpRequest;
use App\Services\Delivery\Carriers\CredentialField;
use App\Services\Delivery\Carriers\Data\CarrierConfig;
use App\Services\Delivery\Carriers\Data\CarrierQuote;
use App\Services\Delivery\Carriers\Data\CarrierToken;
use App\Services\Delivery\Carriers\Data\PointsCursor;
use App\Services\Delivery\Carriers\Data\QuoteRequest;
use App\Services\Delivery\Carriers\Data\ShipmentRef;
use App\Services\Delivery\Carriers\Data\ShipmentRequest;
use Illuminate\Http\Client\Response;
use UnexpectedValueException;

/**
 * A driver over HTTP with an invented protocol, registered in tests under a real service code, to exercise what every
 * real driver goes through: the recorded answers, the host list, the classification of errors and the parallel requests.
 * It is also the smallest example of a driver.
 */
final class RecordedCarrierDriver implements CarrierDriver
{
    public function __construct(
        private readonly CarrierCode $as = CarrierCode::Cdek,
        private readonly string $url = 'https://api.recorded.test',
        private readonly string $token = 'test-key-1234',
        private readonly bool $needsToken = false,
    ) {}

    public function code(): CarrierCode
    {
        return $this->as;
    }

    public function capabilities(): CarrierCapabilities
    {
        return new CarrierCapabilities(quote: true);
    }

    public function status(): DriverStatus
    {
        return DriverStatus::Unverified;
    }

    public function credentialFields(): array
    {
        return [new CredentialField('token', 'Token')];
    }

    public function hosts(CarrierConfig $config): array
    {
        return ['api.recorded.test'];
    }

    public function tokenCall(): ?CarrierCall
    {
        return $this->needsToken ? CarrierCall::http(
            new CarrierHttpRequest('POST', $this->url.'/token/'.$this->as->value),
            fn (Response $response): CarrierToken => new CarrierToken((string) $response->json('token'), 3600),
        ) : null;
    }

    public function authorize(CarrierHttpRequest $request, string $token): CarrierHttpRequest
    {
        return new CarrierHttpRequest($request->method, $request->url, ['Authorization' => 'Bearer '.$token], $request->query);
    }

    public function checkCall(): CarrierCall
    {
        return CarrierCall::local(fn (): bool => true);
    }

    public function quoteCall(QuoteRequest $request): CarrierCall
    {
        return CarrierCall::http(
            new CarrierHttpRequest('GET', $this->url.'/quote', ['Authorization' => 'Bearer '.$this->token], [
                'to' => $request->destination->city, 'index' => $request->destination->postalCode,
                'weight' => $request->weightG, 'size' => $request->lengthMm.'x'.$request->widthMm.'x'.$request->heightMm, 'value' => $request->declaredValue,
            ]),
            function (Response $response): array {
                if ($response->status() === 422) {
                    throw new CarrierRefusal((string) $response->json('error'));
                }

                $tariffs = $response->json('tariffs');

                if (! is_array($tariffs)) {
                    throw new UnexpectedValueException('unreadable answer');
                }

                return array_map(fn (array $t): CarrierQuote => new CarrierQuote(CarrierService::from($t['service']), $t['code'], $t['name'], (int) $t['kopecks'], $t['days_min'], $t['days_max']), $tariffs);
            },
        );
    }

    public function pointsCall(PointsCursor $cursor): CarrierCall
    {
        throw new CarrierUnsupported('points');
    }

    public function createShipmentCall(ShipmentRequest $request): CarrierCall
    {
        throw new CarrierUnsupported('create');
    }

    public function shipmentCall(ShipmentRef $shipment): CarrierCall
    {
        throw new CarrierUnsupported('shipment');
    }

    public function labelCall(ShipmentRef $shipment): CarrierCall
    {
        throw new CarrierUnsupported('label');
    }

    public function cancelCall(ShipmentRef $shipment): CarrierCall
    {
        throw new CarrierUnsupported('cancel');
    }

    public function trackCall(array $shipments): CarrierCall
    {
        throw new CarrierUnsupported('track');
    }
}
