<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\SyncRunState;
use App\Models\DeliveryCounter;
use App\Models\DeliveryRequest;
use App\Models\DeliverySyncRun;
use App\Models\PickupPoint;
use App\Services\Delivery\Shipments\ShipmentLabels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * NF-128: the journal of requests older than 30 days, points inactive for 30 days and reports of synchronisations beyond
 * 20 per service. Runs inside `shop:cleanup`, in portions.
 */
final class DeliveryRetention
{
    public const DAYS = 30;

    public const RUNS_KEPT = 20;

    public const COUNTER_DAYS = 35;

    private const CHUNK = 1000;

    public function purge(float $deadline): int
    {
        $before = now()->subDays(self::DAYS);
        $removed = $this->delete(DeliveryRequest::query()->where('created_at', '<', $before), $deadline)
            + $this->delete(PickupPoint::query()->where('is_active', false)->where('updated_at', '<', $before), $deadline);

        foreach (DeliverySyncRun::query()->toBase()->distinct()->pluck('carrier') as $carrier) {
            $oldestKept = DeliverySyncRun::query()->where('carrier', $carrier)->orderByDesc('sync_no')->skip(self::RUNS_KEPT - 1)->value('sync_no');

            if ($oldestKept !== null) {
                $removed += DeliverySyncRun::query()->where('carrier', $carrier)->where('sync_no', '<', $oldestKept)->where('state', '!=', SyncRunState::Running->value)->delete();
            }
        }

        // AH-03: the day counters; SH-08: labels older than 30 days.
        $removed += DeliveryCounter::query()->where('day', '<', now()->subDays(self::COUNTER_DAYS)->toDateString())->delete();

        return $removed + app(ShipmentLabels::class)->purge($deadline);
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private function delete(Builder $query, float $deadline): int
    {
        $removed = 0;

        do {
            $ids = (clone $query)->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();

            if ($ids !== []) {
                $removed += (clone $query)->whereKey($ids)->delete();
            }
        } while (count($ids) === self::CHUNK && microtime(true) < $deadline);

        return $removed;
    }
}
