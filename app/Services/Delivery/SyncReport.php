<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\SyncRunState;
use App\Models\DeliverySyncRun;
use App\Models\PickupPoint;
use Carbon\CarbonInterface;

/** PP-05: what the settings tab shows about the pickup points of a service. */
final class SyncReport
{
    /** Without a successful synchronisation for longer than this the owner is warned. */
    public const WARN_DAYS = 3;

    /**
     * @return array{points: int, cities: int, success: CarbonInterface|null, last: DeliverySyncRun|null, stale: bool}
     */
    public function of(CarrierCode $carrier): array
    {
        $active = fn () => PickupPoint::query()->where('carrier', $carrier->value)->where('is_active', true);
        $success = DeliverySyncRun::query()->where('carrier', $carrier->value)->where('state', SyncRunState::Done->value)->orderByDesc('sync_no')->first();
        $last = DeliverySyncRun::query()->where('carrier', $carrier->value)->orderByDesc('sync_no')->first();

        return [
            'points' => $active()->count(),
            'cities' => $active()->distinct()->count('city_key'),
            'success' => $success?->finished_at,
            'last' => $last,
            'stale' => $last !== null && ($success === null || $success->finished_at < now()->subDays(self::WARN_DAYS)),
        ];
    }
}
