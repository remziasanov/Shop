<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryState;
use App\Enums\DriverStatus;
use App\Enums\PickupPointType;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Services\Delivery\Carriers\Data\CarrierConfig;
use App\Services\Delivery\Carriers\Data\CarrierQuote;
use App\Services\Delivery\Carriers\Data\CarrierToken;
use App\Services\Delivery\Carriers\Data\LabelFile;
use App\Services\Delivery\Carriers\Data\PointData;
use App\Services\Delivery\Carriers\Data\PointsCursor;
use App\Services\Delivery\Carriers\Data\PointsPage;
use App\Services\Delivery\Carriers\Data\QuoteRequest;
use App\Services\Delivery\Carriers\Data\ShipmentInfo;
use App\Services\Delivery\Carriers\Data\ShipmentReceipt;
use App\Services\Delivery\Carriers\Data\ShipmentRef;
use App\Services\Delivery\Carriers\Data\ShipmentRequest;
use App\Services\Delivery\Carriers\Data\TrackingEvent;
use App\Services\Delivery\Carriers\Data\TrackingSnapshot;
use DateTimeImmutable;

/**
 * DL-15: the built-in test service for tests and local demonstration. Deterministic and offline. Failures are switched
 * on with `config('shop.fake_carrier')`: `['quote' => 'timeout']`, where the key is `token`, `check`, `quote`, `points`, `create`,
 * `info`, `label`, `cancel` or `track` and the value `timeout`, `network`, `server`, `auth`, `limit` or `refusal`.
 * Other answers: `create`/`info` => `pending` (no number yet), `label` => `text` or `huge`, `track` => `unknown_code`.
 */
final class FakeCarrierDriver implements CarrierDriver
{
    public const PAGE_SIZE = 5;

    /** code, region, city, type, name, address, lat, lon */
    private const POINTS = [
        ['MSK-1', '77', 'Москва', 'office', 'Пункт на Тверской', 'ул. Тверская, 7', '55.757000', '37.614000'],
        ['MSK-2', '77', 'Москва', 'locker', 'Постамат у метро Сокол', 'Ленинградский проспект, 68', '55.805000', '37.515000'],
        ['MSK-3', '77', 'Москва', 'office', 'Пункт на Арбате', 'ул. Арбат, 21', '55.750000', '37.592000'],
        ['MSK-4', '77', 'Москва', 'office', 'Пункт на Профсоюзной', 'ул. Профсоюзная, 45', '55.664000', '37.548000'],
        ['KZN-1', '16', 'Казань', 'office', 'Пункт на Баумана', 'ул. Баумана, 36', '55.790000', '49.116000'],
        ['KZN-2', '16', 'Казань', 'locker', 'Постамат на Ямашева', 'проспект Ямашева, 46', '55.827000', '49.104000'],
        ['KZN-3', '16', 'Казань', 'office', 'Пункт на Ленина', 'ул. Ленина, 10', '55.796000', '49.107000'],
        ['KZN-4', '16', 'Казань', 'office', 'Пункт на Декабристов', 'ул. Декабристов, 85', '55.822000', '49.099000'],
        ['SMR-1', '63', 'Самара', 'office', 'Пункт на Ленина', 'ул. Ленина, 10', '53.195000', '50.100000'],
        ['SMR-2', '63', 'Самара', 'office', 'Пункт на Ново-Садовой', 'ул. Ново-Садовая, 160', '53.225000', '50.158000'],
        ['SMR-3', '63', 'Самара', 'locker', 'Постамат на Московском шоссе', 'Московское шоссе, 81', '53.211000', '50.183000'],
        ['SMR-4', '63', 'Самара', 'office', 'Пункт у вокзала', 'Комсомольская площадь, 1', '53.187000', '50.091000'],
    ];

    public function code(): CarrierCode
    {
        return CarrierCode::Fake;
    }

    public function capabilities(): CarrierCapabilities
    {
        return new CarrierCapabilities(quote: true, pickupPoints: true, shipments: true, label: true, cancel: true, tracking: true, cashOnDelivery: true);
    }

    public function status(): DriverStatus
    {
        return DriverStatus::Fake;
    }

    public function credentialFields(): array
    {
        return [new CredentialField('token', __('delivery.carriers.fake_token'))];
    }

    public function hosts(CarrierConfig $config): array
    {
        return [];
    }

    /** The test service works with a token, as a real one may; switched to fail with the key `token`. */
    public function tokenCall(): CarrierCall
    {
        return CarrierCall::local(function (): CarrierToken {
            $this->fail('token');

            return new CarrierToken('fake-access-token', 3600);
        });
    }

    public function authorize(CarrierHttpRequest $request, string $token): CarrierHttpRequest
    {
        return $request;
    }

    public function checkCall(): CarrierCall
    {
        return CarrierCall::local(function (): bool {
            $this->fail('check');

            return true;
        });
    }

    public function quoteCall(QuoteRequest $request): CarrierCall
    {
        return CarrierCall::local(function () use ($request): array {
            $this->fail('quote');

            $distance = abs((int) $request->origin->regionCode - (int) $request->destination->regionCode) % 10;
            $base = 20_000 + 5_000 * intdiv($request->weightG + 999, 1000) + 1_000 * $distance;

            return [
                new CarrierQuote(CarrierService::Pickup, 'FAKE-PVZ', 'До пункта выдачи', $base, 2, 3),
                new CarrierQuote(CarrierService::Courier, 'FAKE-DOOR', 'Курьером до двери', $base + 15_000, 2, 4),
                new CarrierQuote(CarrierService::Courier, 'FAKE-DOOR-X', 'Курьером, экспресс', $base + 40_000, 1, 2),
                new CarrierQuote(CarrierService::Post, 'FAKE-POST', 'До почтового отделения', max(10_000, $base - 5_000), 5, 9),
            ];
        });
    }

    public function pointsCall(PointsCursor $cursor): CarrierCall
    {
        return CarrierCall::local(function () use ($cursor): PointsPage {
            $this->fail('points');

            $all = array_values(array_filter(self::POINTS, fn (array $row): bool => $cursor->regions === [] || in_array($row[1], $cursor->regions, true)));
            $page = max(0, (int) ($cursor->state['page'] ?? 0));
            $points = array_map(fn (array $row): PointData => new PointData(
                code: $row[0],
                type: PickupPointType::from($row[3]),
                name: $row[4],
                regionCode: $row[1],
                city: $row[2],
                address: $row[5],
                carrierCityCode: 'FC-'.$row[1],
                postalCode: $row[1].'0000',
                lat: $row[6],
                lon: $row[7],
                workTime: 'Ежедневно 10:00–20:00',
                maxWeightG: $row[3] === 'locker' ? 15_000 : null,
                maxSideMm: $row[3] === 'locker' ? 600 : null,
                cash: $row[3] === 'office',
                card: true,
            ), array_slice($all, $page * self::PAGE_SIZE, self::PAGE_SIZE));

            return new PointsPage($points, ($page + 1) * self::PAGE_SIZE < count($all) ? new PointsCursor($cursor->regions, ['page' => $page + 1]) : null);
        });
    }

    public function createShipmentCall(ShipmentRequest $request): CarrierCall
    {
        return CarrierCall::local(function () use ($request): ShipmentReceipt {
            $this->fail('create');

            return new ShipmentReceipt('fake-'.$request->uuid, $this->scenario('create') === 'pending' ? null : 'FAKE'.sprintf('%010d', crc32($request->uuid)), 30_000);
        });
    }

    public function shipmentCall(ShipmentRef $shipment): CarrierCall
    {
        return CarrierCall::local(function () use ($shipment): ShipmentInfo {
            $this->fail('info');

            return new ShipmentInfo(true, 'fake-'.$shipment->uuid, $this->scenario('info') === 'pending' ? null : 'FAKE'.sprintf('%010d', crc32($shipment->uuid)), 30_000);
        });
    }

    public function labelCall(ShipmentRef $shipment): CarrierCall
    {
        return CarrierCall::local(function (): LabelFile {
            $this->fail('label');

            return new LabelFile(match ($this->scenario('label')) {
                'text' => '<html>not a label</html>',
                'huge' => "%PDF-1.4\n".str_repeat('0', 5 * 1024 * 1024),
                default => "%PDF-1.4\n% test label\n%%EOF\n",
            });
        });
    }

    public function cancelCall(ShipmentRef $shipment): CarrierCall
    {
        return CarrierCall::local(function (): bool {
            $this->fail('cancel');

            return true;
        });
    }

    /** The scenario of a parcel by the age of the shipment: accepted 1 h, in transit 1 day, arrived 3, delivered 4. */
    public function trackCall(array $shipments): CarrierCall
    {
        return CarrierCall::local(function () use ($shipments): array {
            $this->fail('track');

            return array_map(function (ShipmentRef $ref): TrackingSnapshot {
                $start = $ref->createdAt ?? new DateTimeImmutable;
                $hours = intdiv(now()->getTimestamp() - $start->getTimestamp(), 3600);
                $events = [];

                foreach ([0 => DeliveryState::Created, 1 => DeliveryState::Accepted, 24 => DeliveryState::InTransit, 72 => DeliveryState::Arrived, 96 => DeliveryState::Delivered] as $after => $state) {
                    if ($hours >= $after) {
                        $events[] = new TrackingEvent('FAKE_'.strtoupper($state->value), $state, $start->modify('+'.$after.' hours'));
                    }
                }

                if ($this->scenario('track') === 'unknown_code') {
                    $events[] = new TrackingEvent('ZZ_99', DeliveryState::Unknown, $start->modify('+'.max(0, $hours).' hours'), 'Неизвестный статус');
                }

                return new TrackingSnapshot($ref, $events);
            }, $shipments);
        });
    }

    private function scenario(string $operation): ?string
    {
        return config('shop.fake_carrier')[$operation] ?? null;
    }

    /**
     * @throws CarrierFailure
     * @throws CarrierRefusal
     */
    private function fail(string $operation): void
    {
        $token = app(CarrierManager::class)->secrets(CarrierCode::Fake)['token'] ?? '';
        $kind = $token === 'wrong' && $operation === 'check' ? 'auth' : $this->scenario($operation);

        match ($kind) {
            null, 'pending', 'text', 'huge', 'unknown_code' => null,
            'refusal' => throw new CarrierRefusal('The test service refuses this request.'),
            'timeout' => throw new CarrierFailure(DeliveryFailureKind::Timeout, 'timed out'),
            'network' => throw new CarrierFailure(DeliveryFailureKind::Network, 'network'),
            'auth' => throw new CarrierFailure(DeliveryFailureKind::Auth, 'HTTP 401', 401),
            'limit' => throw new CarrierFailure(DeliveryFailureKind::Limit, 'HTTP 429', 429),
            default => throw new CarrierFailure(DeliveryFailureKind::ServerError, 'HTTP 500', 500),
        };
    }
}
