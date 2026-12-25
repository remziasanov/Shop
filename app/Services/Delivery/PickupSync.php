<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\QuoteMode;
use App\Enums\SyncRunState;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Jobs\RebuildDeliveryCities;
use App\Models\DeliverySyncRun;
use App\Models\PickupPoint;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\PointData;
use App\Services\Delivery\Carriers\Data\PointsCursor;
use App\Services\Delivery\Carriers\Data\PointsPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PP-04, PP-05, PP-10: loads the pickup points of one service portion by portion. The list the buyers see changes only
 * after the last portion, and only when at least 70% of the previous number of points arrived.
 */
final class PickupSync
{
    public const STEP_SECONDS = 25;

    /** Time to store a page: no further page is started with less than its timeout plus this left of the step. */
    public const MARGIN_SECONDS = 2;

    public const BATCH = 500;

    public const MAX_ATTEMPTS = 3;

    public const MIN_SHARE_PERCENT = 70;

    /** A running run nobody touched for this long is continued by `shop:delivery`. */
    public const STALLED_MINUTES = 5;

    private const UPDATED = ['type', 'name', 'region_code', 'city', 'city_key', 'carrier_city_code', 'postal_code', 'address', 'address_key', 'lat', 'lon', 'work_time', 'phone', 'note', 'max_weight_g', 'max_side_mm', 'cash', 'card', 'sync_no', 'synced_at', 'updated_at'];

    public function __construct(
        private readonly CarrierManager $carriers,
        private readonly CarrierClient $client,
        private readonly DeliveryFeatures $features,
        private readonly OrderDeliveryRecorder $deliveries,
    ) {}

    /** Whether the points of this service are loaded at all (PP-01). */
    public function loads(CarrierCode $carrier): bool
    {
        return $this->features->pickup() && $this->features->carrier($carrier)
            && $this->carriers->driver($carrier)->capabilities()->pickupPoints && $this->carriers->config($carrier)->loadPoints;
    }

    /** The running run of the service, or a new one. */
    public function start(CarrierCode $carrier): DeliverySyncRun
    {
        $running = DeliverySyncRun::query()->where('carrier', $carrier->value)->where('state', SyncRunState::Running->value)->first();

        if ($running !== null) {
            return $running;
        }

        $regions = $this->carriers->config($carrier)->regions;
        $previous = PickupPoint::query()->where('carrier', $carrier->value)->where('is_active', true)
            ->when($regions !== [], fn (Builder $query): Builder => $query->whereIn('region_code', $regions))
            ->count();
        $run = new DeliverySyncRun([
            'carrier' => $carrier,
            'sync_no' => (int) DeliverySyncRun::query()->where('carrier', $carrier->value)->max('sync_no') + 1,
            'cursor' => ['state' => [], 'regions' => $regions, 'previous' => $previous],
            'started_at' => now(),
        ]);
        $run->forceFill(['state' => SyncRunState::Running])->save();

        return $run;
    }

    /**
     * @return list<DeliverySyncRun> runs a lost job left behind
     */
    public function stalled(): array
    {
        return array_values(DeliverySyncRun::query()->where('state', SyncRunState::Running->value)
            ->where('updated_at', '<', now()->subMinutes(self::STALLED_MINUTES))->get()->all());
    }

    /**
     * Loads portions until the time is up.
     *
     * @return bool true when another job must continue
     */
    public function step(int $runId, float $deadline): bool
    {
        $run = DeliverySyncRun::query()->find($runId);

        if ($run === null || $run->state !== SyncRunState::Running) {
            return false;
        }

        $lock = Cache::lock('delivery:sync:'.$run->carrier->value, 60);

        if (! $lock->get()) {
            return false;
        }

        try {
            if (! $this->loads($run->carrier)) {
                $this->fail($run, __('delivery.sync.switched_off'));

                return false;
            }

            do {
                $page = $this->page($run);

                if ($page === null) {
                    return false;
                }

                $this->store($run, $page->points);

                if ($page->next === null) {
                    $this->finish($run);

                    return false;
                }

                $run->cursor = ['state' => $page->next->state] + (array) $run->cursor;
                $run->attempts = 0;
                $run->save();
            } while (microtime(true) + CarrierClient::BACKGROUND_PAGE_TIMEOUTS[1] + self::MARGIN_SECONDS < $deadline);

            return true;
        } catch (Throwable $e) {
            // Anything else (a broken driver, the database) counts as an attempt too, else the run would repeat for ever.
            report($e);
            $this->attempt($runId, class_basename($e));

            return false;
        } finally {
            $lock->release();
        }
    }

    /** One failed attempt of a run; the third one fails it. */
    private function attempt(int $runId, string $error): void
    {
        // Read again: the failed step may have left changes that were rolled back.
        $run = DeliverySyncRun::query()->find($runId);

        if ($run === null || $run->state !== SyncRunState::Running) {
            return;
        }

        $run->attempts++;
        $run->error = mb_substr($error, 0, 300);

        if ($run->attempts >= self::MAX_ATTEMPTS) {
            $this->fail($run, $run->error);
        } else {
            $run->save();
        }
    }

    private function page(DeliverySyncRun $run): ?PointsPage
    {
        $cursor = (array) $run->cursor;

        try {
            return $this->client->send(
                $run->carrier,
                $this->carriers->driver($run->carrier)->pointsCall(new PointsCursor((array) ($cursor['regions'] ?? []), (array) ($cursor['state'] ?? []))),
                DeliveryRequestOperation::Points,
                QuoteMode::Staff,
            );
        } catch (CarrierFailure|CarrierRefusal $e) {
            // Over the limit of requests: the next run of the command continues, this is not an attempt.
            if ($e instanceof CarrierFailure && $e->kind === DeliveryFailureKind::Limit) {
                $run->touch();

                return null;
            }

            $run->attempts++;
            $run->error = mb_substr($e->getMessage(), 0, 300);

            if ($run->attempts >= self::MAX_ATTEMPTS || $e instanceof CarrierRefusal) {
                $this->fail($run, (string) $run->error);
            } else {
                $run->save();
            }

            return null;
        }
    }

    /**
     * @param  list<PointData>  $points
     */
    private function store(DeliverySyncRun $run, array $points): void
    {
        foreach (array_chunk($points, self::BATCH) as $chunk) {
            $rows = [];
            $unplaced = 0;

            foreach ($chunk as $point) {
                $row = $this->row($run, $point);

                if ($row === null) {
                    $run->skipped++;

                    continue;
                }

                $unplaced += $row['region_code'] === null ? 1 : 0;
                $rows[$row['code']] = $row;
            }

            if ($rows === []) {
                continue;
            }

            $known = PickupPoint::query()->where('carrier', $run->carrier->value)->whereIn('code', array_keys($rows))->count();
            // A new point stays hidden until the whole list arrived.
            PickupPoint::query()->upsert(array_values($rows), ['carrier', 'code'], self::UPDATED);

            $run->added += count($rows) - $known;
            $run->updated += $known;
            $run->skipped += $unplaced;
        }

        $run->loaded = PickupPoint::query()->where('carrier', $run->carrier->value)->where('sync_no', $run->sync_no)->count();
        $run->save();
    }

    /**
     * The texts of a service are untrusted (NF-131): markup and control characters are removed and they are cut.
     *
     * @return array<string, mixed>|null null = unusable
     */
    private function row(DeliverySyncRun $run, PointData $point): ?array
    {
        $code = trim($point->code);
        $name = $this->clean($point->name, 150);
        $city = $this->clean($point->city, 100);
        $address = $this->clean($point->address, 300);

        if (preg_match('/^[\p{L}\p{N}_.\-]{1,64}$/u', $code) !== 1 || $name === null || $city === null || $address === null || CityKey::of($city) === '') {
            return null;
        }

        $region = $point->regionCode !== null && Regions::exists($point->regionCode) ? $point->regionCode : null;
        $coordinate = fn (?string $value, int $max): ?string => $value !== null && preg_match('/^-?\d{1,3}(\.\d+)?$/', $value) === 1 && abs((int) $value) <= $max
            ? preg_replace('/(\.\d{6})\d+$/', '$1', $value) : null;
        $positive = fn (?int $value): ?int => $value !== null && $value > 0 && $value <= 100_000_000 ? $value : null;
        $now = now()->format('Y-m-d H:i:s');

        return [
            'carrier' => $run->carrier->value,
            'code' => $code,
            'type' => $point->type->value,
            'name' => $name,
            'region_code' => $region,
            'city' => $city,
            'city_key' => CityKey::of($city),
            'carrier_city_code' => $this->clean($point->carrierCityCode, 40),
            'postal_code' => $point->postalCode !== null && preg_match('/^\d{6}$/', $point->postalCode) === 1 ? $point->postalCode : null,
            'address' => $address,
            'address_key' => PickupPointSearch::normalize($address.' '.$name),
            'lat' => $coordinate($point->lat, 90),
            'lon' => $coordinate($point->lon, 180),
            'work_time' => $this->clean($point->workTime, 300),
            'phone' => $this->clean($point->phone, 60),
            'note' => $this->clean($point->note, 500),
            'max_weight_g' => $positive($point->maxWeightG),
            'max_side_mm' => $positive($point->maxSideMm),
            'cash' => $point->cash,
            'card' => $point->card,
            'is_active' => false,
            'sync_no' => $run->sync_no,
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function clean(?string $text, int $max): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = mb_scrub($text, 'UTF-8');
        $text = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($text)));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** The last portion arrived: the list of the buyers changes, or stays when too little came (the 70% rule). */
    private function finish(DeliverySyncRun $run): void
    {
        $previous = (int) (($run->cursor ?? [])['previous'] ?? 0);

        if ($run->loaded * 100 < $previous * self::MIN_SHARE_PERCENT) {
            $this->fail($run, __('delivery.sync.too_few', ['loaded' => $run->loaded, 'previous' => $previous]));

            return;
        }

        DB::transaction(function () use ($run): void {
            $query = fn (): Builder => PickupPoint::query()->where('carrier', $run->carrier->value);
            $query()->where('sync_no', $run->sync_no)->where('is_active', false)->update(['is_active' => true]);

            $gone = array_map(intval(...), $query()->where('is_active', true)->where('sync_no', '<', $run->sync_no)->pluck('id')->all());

            foreach (array_chunk($gone, self::BATCH) as $ids) {
                PickupPoint::query()->whereKey($ids)->update(['is_active' => false]);
                // PP-10: the buyer is told nothing.
                $this->deliveries->markPointsGone($ids);
            }

            $run->deactivated = count($gone);
            $run->error = null;
            $run->finished_at = now();
            $run->forceFill(['state' => SyncRunState::Done])->save();
        });

        RebuildDeliveryCities::dispatch(now()->format('Y-m-d H:i:s'));
    }

    private function fail(DeliverySyncRun $run, string $error): void
    {
        $run->error = mb_substr($error, 0, 300);
        $run->finished_at = now();
        $run->forceFill(['state' => SyncRunState::Failed])->save();
    }
}
