<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierAnswerStatus;
use App\Enums\CarrierCode;
use App\Enums\DeclaredValue;
use App\Enums\DeliveryRequestOperation;
use App\Enums\QuoteMode;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\CarrierConfig;
use App\Services\Delivery\Carriers\Data\CarrierQuote;
use App\Services\Delivery\Carriers\Data\Place;
use App\Services\Delivery\Carriers\Data\QuoteRequest;
use App\Settings\DeliverySettings;
use App\Support\AtomicRateLimiter;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * DL-08, DL-09: asks all services at once about one parcel and one city. The fresh cache (6 hours by default) costs no
 * request; a refusal is remembered for 30 minutes; a failure falls back to a copy kept for 7 days. The request carries
 * places, weight, size, declared value and tariffs only (NF-132).
 */
final class CarrierQuotes
{
    public const STALE_SECONDS = 7 * 86400;

    public const REFUSAL_SECONDS = 1800;

    /** Storefront calculations of one address that may reach the services, per minute. */
    public const REQUESTS_PER_MINUTE = 20;

    public function __construct(
        private readonly CarrierManager $carriers,
        private readonly CarrierClient $client,
        private readonly DeliverySettings $settings,
        private readonly CityDirectory $cities,
    ) {}

    /**
     * @param  list<CarrierCode>  $carriers  enabled services (the caller checks the switches)
     * @return array<string, CarrierAnswer> by carrier code
     */
    public function for(array $carriers, Destination $destination, Parcel $parcel, int $itemsTotal, QuoteMode $mode): array
    {
        $answers = [];
        $calls = [];
        $pending = [];
        // The identifiers of the city the services use (PP-03), from the cache.
        $codes = $carriers === [] ? [] : array_filter($this->cities->carriersOf($destination->regionCode, $destination->cityKey), fn (string $code): bool => $code !== '');

        foreach ($carriers as $code) {
            $config = $this->carriers->config($code);
            $cityCode = $codes[$code->value] ?? null;

            if ($parcel->weightG > $config->maxWeightG || ($config->maxSideMm !== null && max($parcel->lengthMm, $parcel->widthMm, $parcel->heightMm) > $config->maxSideMm)) {
                $answers[$code->value] = new CarrierAnswer(CarrierAnswerStatus::TooHeavy);

                continue;
            }

            if ($cityCode === null && $destination->postalCode === null) {
                $answers[$code->value] = new CarrierAnswer(CarrierAnswerStatus::NoPlace);

                continue;
            }

            $request = $this->request($config, $destination, $cityCode, $parcel, $itemsTotal);
            $key = $this->cacheKey($code, $config, $request, $destination->cityKey);
            $cached = Cache::get('delivery:quote:'.$key);

            if (is_array($cached)) {
                $answers[$code->value] = new CarrierAnswer(CarrierAnswerStatus::Fresh, $this->quotes($cached), $cityCode);
            } elseif (Cache::has('delivery:refusal:'.$key)) {
                $answers[$code->value] = new CarrierAnswer(CarrierAnswerStatus::Refusal);
            } elseif ($mode === QuoteMode::Submit) {
                $answers[$code->value] = new CarrierAnswer(CarrierAnswerStatus::NotAsked, [], $cityCode);
            } elseif ($mode === QuoteMode::Stored) {
                $answers[$code->value] = $this->stale($key, $cityCode);
            } else {
                try {
                    $calls[$code->value] = $this->carriers->driver($code)->quoteCall($request);
                    $pending[$code->value] = [$key, $cityCode];
                } catch (Throwable) {
                    // A driver that cannot even describe the call (no token) is a failing service.
                    $answers[$code->value] = $this->stale($key, $cityCode);
                }
            }
        }

        // A visitor cannot make the shop ask the services without end. Over the limit nothing is priced: a fallback is
        // for a failing service only, never something a buyer can bring about.
        if ($calls !== [] && $mode === QuoteMode::Storefront && AtomicRateLimiter::hit('delivery:quotes:'.request()->ip(), 60) > self::REQUESTS_PER_MINUTE) {
            foreach ($pending as $carrier => [$key, $cityCode]) {
                $answers[$carrier] = new CarrierAnswer(CarrierAnswerStatus::NotAsked, [], $cityCode);
            }

            return $answers;
        }

        if ($calls === []) {
            return $answers;
        }

        foreach ($this->client->pool($calls, DeliveryRequestOperation::Quote, $mode) as $carrier => $result) {
            [$key, $cityCode] = $pending[$carrier];

            if ($result instanceof CarrierRefusal) {
                Cache::put('delivery:refusal:'.$key, true, self::REFUSAL_SECONDS);
                $answers[$carrier] = new CarrierAnswer(CarrierAnswerStatus::Refusal);
            } elseif ($result instanceof CarrierFailure || ! is_array($result)) {
                $answers[$carrier] = $this->stale($key, $cityCode);
            } else {
                $rows = array_values(array_map(fn (CarrierQuote $quote): array => $quote->toArray(), $result));
                $hours = min(24, max(1, $this->settings->quote_cache_hours));
                Cache::put('delivery:quote:'.$key, $rows, $hours * 3600);
                Cache::put('delivery:stale:'.$key, $rows, self::STALE_SECONDS);
                $answers[$carrier] = new CarrierAnswer(CarrierAnswerStatus::Fresh, $this->quotes($rows), $cityCode);
            }
        }

        return $answers;
    }

    private function stale(string $key, ?string $cityCode): CarrierAnswer
    {
        $rows = Cache::get('delivery:stale:'.$key);

        return is_array($rows) ? new CarrierAnswer(CarrierAnswerStatus::Stale, $this->quotes($rows), $cityCode) : new CarrierAnswer(CarrierAnswerStatus::Failed, [], $cityCode);
    }

    /**
     * @param  array<mixed>  $rows
     * @return list<CarrierQuote>
     */
    private function quotes(array $rows): array
    {
        return array_values(array_filter(array_map(fn (mixed $row): ?CarrierQuote => is_array($row) ? CarrierQuote::fromArray($row) : null, $rows)));
    }

    private function request(CarrierConfig $config, Destination $destination, ?string $cityCode, Parcel $parcel, int $itemsTotal): QuoteRequest
    {
        // DL-09: weight up to 100 g below a kilogram and 500 g above, sides up to 5 cm, value up to 1000 rubles.
        $up = fn (int $value, int $step): int => intdiv($value + $step - 1, $step) * $step;
        $declared = $config->declaredValue === DeclaredValue::Items ? $up($itemsTotal, 100_000) : 0;

        return new QuoteRequest(
            new Place($config->originRegion, $config->originCity, $config->originPostal === '' ? null : $config->originPostal),
            new Place($destination->regionCode, $destination->city, $destination->postalCode, $cityCode),
            $up($parcel->weightG, $parcel->weightG <= 1000 ? 100 : 500),
            $up($parcel->lengthMm, 50),
            $up($parcel->widthMm, 50),
            $up($parcel->heightMm, 50),
            $declared,
            $config->tariffs,
        );
    }

    private function cacheKey(CarrierCode $code, CarrierConfig $config, QuoteRequest $request, string $cityKey): string
    {
        return sha1((string) json_encode([
            $code->value, $config->environment, $this->carriers->fingerprint($code),
            $request->origin, $request->destination->regionCode, $cityKey, $request->destination->carrierCityCode, $request->destination->postalCode,
            $request->weightG, $request->lengthMm, $request->widthMm, $request->heightMm, $request->declaredValue, $request->tariffs,
        ]));
    }
}
