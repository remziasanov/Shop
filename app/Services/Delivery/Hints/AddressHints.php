<?php

declare(strict_types=1);

namespace App\Services\Delivery\Hints;

use App\Enums\CarrierCheckResult;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Enums\HintKind;
use App\Enums\HintPlace;
use App\Exceptions\CarrierFailure;
use App\Models\DeliveryCity;
use App\Models\DeliveryCounter;
use App\Models\User;
use App\Services\Delivery\Carriers\CarrierBreaker;
use App\Services\Delivery\Carriers\CarrierJournal;
use App\Services\Delivery\CityKey;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Regions;
use App\Services\Users\PermissionService;
use App\Settings\DeliverySettings;
use App\Support\AtomicRateLimiter;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * AH-01…AH-07: address hints through the server of the shop. Answers are cached for a day by the normalised question
 * (nothing about the visitor), the shop stops on its own at the daily limit, and every failure just means «no hints».
 * The typed text is in no log and no journal.
 */
final class AddressHints
{
    public const JOURNAL_NAME = 'dadata';

    public const COUNTER = 'hints';

    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 100;

    public const MAX_ROWS = 7;

    public const CACHE_SECONDS = 24 * 3600;

    /** Cities of the shop's own table that make the service unnecessary. */
    public const ENOUGH_CITIES = 5;

    public const ALERT_PERCENT = 80;

    public const CHECKS_PER_MINUTE = 6;

    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly DeliverySettings $settings,
        private readonly DadataClient $client,
        private readonly CarrierBreaker $breaker,
        private readonly CarrierJournal $journal,
        private readonly PermissionService $permissions,
    ) {}

    public function shownAt(HintPlace $place): bool
    {
        return $this->features->hints() && $this->settings->{$place->setting()};
    }

    /**
     * @return list<array{text: string, region: string|null, city: string|null, line: string|null, postal: string|null, lat: string|null, lon: string|null}>
     */
    public function suggest(HintKind $kind, string $query, ?string $region = null, ?string $city = null): array
    {
        $query = $this->clean($query, self::MAX_LENGTH);

        if (! $this->features->hints() || mb_strlen((string) $query) < self::MIN_LENGTH) {
            return [];
        }

        $region = Regions::exists($region) ? $region : null;
        $city = $kind === HintKind::Street ? $this->clean((string) $city, Destination::MAX_CITY) : null;

        if ($kind === HintKind::City) {
            $known = $this->knownCities((string) $query, $region);

            if (count($known) >= self::ENOUGH_CITIES) {
                return $known;
            }
        }

        $key = 'delivery:hint:'.sha1((string) json_encode([$kind->value, $region, $city === null ? '' : CityKey::of($city), mb_strtolower((string) $query)]));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $body = ['query' => $query, 'count' => self::MAX_ROWS];
        $location = array_filter(['kladr_id' => $region, 'city' => $city]);
        $body += $kind === HintKind::City
            ? ['from_bound' => ['value' => 'city'], 'to_bound' => ['value' => 'settlement']]
            : ['from_bound' => ['value' => 'street'], 'to_bound' => ['value' => 'house']];

        if ($location !== []) {
            $body['locations'] = [$location];
        }

        $rows = $this->ask((string) $this->settings->hints_key, $body);

        if ($rows === null) {
            return [];
        }

        $rows = array_values(array_filter(array_map(fn (array $row): ?array => $this->row($row), array_slice($rows, 0, self::MAX_ROWS))));
        Cache::put($key, $rows, self::CACHE_SECONDS);

        if ($kind === HintKind::City) {
            foreach ($rows as $row) {
                if ($row['region'] !== null && $row['city'] !== null) {
                    Cache::put($this->cityKey($row['region'], $row['city']), [$row['city'], $row['postal']], self::CACHE_SECONDS);
                }
            }
        }

        return $rows;
    }

    /**
     * AH-06: a city the service has named and the buyer took joins the list of cities; typed text never does.
     */
    public function rememberCity(mixed $region, mixed $city): void
    {
        if (! is_string($region) || ! is_string($city) || ! $this->features->hints()) {
            return;
        }

        $known = Cache::get($this->cityKey($region, $city));

        if (is_array($known) && Regions::exists($region)) {
            DeliveryCity::query()->firstOrCreate(
                ['region_code' => $region, 'city_key' => CityKey::of((string) $known[0])],
                ['name' => $known[0], 'postal_code' => $known[1], 'points_count' => 0],
            );
        }
    }

    /** «Проверить ключ» (AH-01): one request «Москва»; null = not asked. */
    public function check(int $userId): ?CarrierCheckResult
    {
        if (blank($this->settings->hints_key) || AtomicRateLimiter::hit('delivery:hints-check:'.$userId, 60) > self::CHECKS_PER_MINUTE || ! $this->take()) {
            return null;
        }

        try {
            $this->client->suggest((string) $this->settings->hints_key, ['query' => 'Москва', 'count' => 1]);
            $result = CarrierCheckResult::Ok;
            $this->journal->record(self::JOURNAL_NAME, DeliveryRequestOperation::Check, DeliveryRequestOutcome::Ok);
        } catch (CarrierFailure $e) {
            $result = $e->kind === DeliveryFailureKind::Auth ? CarrierCheckResult::BadKeys : CarrierCheckResult::NoAnswer;
            $this->journal->record(self::JOURNAL_NAME, DeliveryRequestOperation::Check, DeliveryRequestOutcome::Failure, $e->kind, $e->httpStatus);
        }

        $this->settings->hints_check = ['result' => $result->value, 'at' => now()->toIso8601String()];
        $this->settings->save();

        return $result;
    }

    public function dailyLimit(): int
    {
        return min(100_000, max(100, $this->settings->hints_daily_limit));
    }

    public function usedToday(): int
    {
        return (int) DeliveryCounter::query()->where('day', now()->toDateString())->where('name', self::COUNTER)->value('value');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>|null null = no answer to use
     */
    private function ask(string $key, array $body): ?array
    {
        if ($this->breaker->hintsPaused() || ! $this->take()) {
            return null;
        }

        $started = microtime(true);
        $took = fn (): int => (int) round((microtime(true) - $started) * 1000);

        try {
            $rows = $this->client->suggest($key, $body);
        } catch (CarrierFailure $e) {
            $this->breaker->hintsFailed();
            $this->journal->record(self::JOURNAL_NAME, DeliveryRequestOperation::Hint, DeliveryRequestOutcome::Failure, $e->kind, $e->httpStatus, $took());

            return null;
        }

        $this->breaker->hintsSucceeded();
        $this->journal->record(self::JOURNAL_NAME, DeliveryRequestOperation::Hint, DeliveryRequestOutcome::Ok, null, 200, $took());

        return $rows;
    }

    /** AH-03: one request of the day, by a single conditional UPDATE; false at the limit. */
    private function take(): bool
    {
        $day = now()->toDateString();
        $limit = $this->dailyLimit();

        DeliveryCounter::query()->insertOrIgnore(['day' => $day, 'name' => self::COUNTER, 'value' => 0]);

        if (DeliveryCounter::query()->where('day', $day)->where('name', self::COUNTER)->where('value', '<', $limit)->increment('value') !== 1) {
            return false;
        }

        if ($this->usedToday() >= intdiv($limit * self::ALERT_PERCENT, 100) && Cache::add('delivery:hints-alert:'.$day, 1, 86400)) {
            $this->alertStaff($limit);
        }

        return true;
    }

    private function alertStaff(int $limit): void
    {
        try {
            $staff = User::query()->where('is_active', true)->limit(200)->get()
                ->filter(fn (User $user): bool => $this->permissions->allows($user, 'settings.delivery.update'));

            if ($staff->isNotEmpty()) {
                Notification::make()->warning()->title(__('delivery.hints.limit_alert', ['percent' => self::ALERT_PERCENT, 'limit' => $limit]))->sendToDatabase($staff);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<array{text: string, region: string|null, city: string|null, line: string|null, postal: string|null, lat: string|null, lon: string|null}>
     */
    private function knownCities(string $query, ?string $region): array
    {
        $prefix = str_replace(['%', '_'], '', CityKey::of($query));

        if ($prefix === '') {
            return [];
        }

        return array_values(DeliveryCity::query()->when($region !== null, fn ($q) => $q->where('region_code', $region))
            ->where('city_key', 'like', $prefix.'%')->orderByDesc('points_count')->orderBy('name')->limit(self::MAX_ROWS)->get()
            ->map(fn (DeliveryCity $city): array => [
                'text' => $city->name.', '.Regions::name($city->region_code), 'region' => $city->region_code, 'city' => $city->name,
                'line' => null, 'postal' => $city->postal_code, 'lat' => null, 'lon' => null,
            ])->all());
    }

    /**
     * Only these fields go to the browser; everything else of the answer is dropped (AH-02).
     *
     * @param  array<string, mixed>  $row
     * @return array{text: string, region: string|null, city: string|null, line: string|null, postal: string|null, lat: string|null, lon: string|null}|null
     */
    private function row(array $row): ?array
    {
        $data = is_array($row['data'] ?? null) ? $row['data'] : [];
        $string = fn (string $key, int $max): ?string => $this->clean(is_scalar($data[$key] ?? null) ? (string) $data[$key] : '', $max);
        $text = $this->clean(is_string($row['value'] ?? null) ? $row['value'] : '', 200);
        $region = substr((string) $string('region_kladr_id', 20), 0, 2);
        $street = $string('street_with_type', 150);
        $house = $string('house', 20);
        $postal = $string('postal_code', 6);
        $coordinate = fn (string $key): ?string => preg_match('/^-?\d{1,3}(\.\d+)?$/', (string) $string($key, 20)) === 1 ? $string($key, 20) : null;

        return $text === null ? null : [
            'text' => $text,
            'region' => Regions::exists($region) ? $region : null,
            'city' => $string('city', Destination::MAX_CITY) ?? $string('settlement', Destination::MAX_CITY),
            'line' => $street === null || $house === null ? $street : __('delivery.hints.line', ['street' => $street, 'house' => $house]),
            'postal' => preg_match('/^\d{6}$/', (string) $postal) === 1 ? $postal : null,
            'lat' => $coordinate('geo_lat'),
            'lon' => $coordinate('geo_lon'),
        ];
    }

    private function cityKey(string $region, string $city): string
    {
        return 'delivery:hint-city:'.sha1($region.'|'.CityKey::of($city));
    }

    /** Texts from the browser and the service are untrusted (NF-131). */
    private function clean(string $value, int $length): ?string
    {
        $value = trim((string) preg_replace('/[\p{C}<>\s]+/u', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
