<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Models\ApiIdempotencyKey;
use App\Models\ApiRequest;
use App\Services\Integrations\Api\ApiFeatures;
use App\Settings\IntegrationSettings;

/**
 * The steps of `shop:cleanup` for the API (API-10, API-12), in chunks. No query while the API was never switched on.
 */
final class ApiMaintenance
{
    /** API-10. */
    public const IDEMPOTENCY_HOURS = 24;

    private const CHUNK = 1000;

    public function __construct(private readonly ApiFeatures $features) {}

    public function purgeRequests(float $deadline): int
    {
        if (! $this->features->seen()) {
            return 0;
        }

        $before = now()->subDays(app(IntegrationSettings::class)->api_journal_days);
        $purged = 0;

        do {
            $ids = ApiRequest::query()->where('created_at', '<', $before)->orderBy('id')->limit(self::CHUNK)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : ApiRequest::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === self::CHUNK && microtime(true) < $deadline);

        return $purged;
    }

    public function purgeIdempotencyKeys(float $deadline): int
    {
        if (! $this->features->seen()) {
            return 0;
        }

        $before = now()->subHours(self::IDEMPOTENCY_HOURS);
        $purged = 0;

        do {
            $ids = ApiIdempotencyKey::query()->where('created_at', '<', $before)->orderBy('id')->limit(self::CHUNK)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : ApiIdempotencyKey::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === self::CHUNK && microtime(true) < $deadline);

        return $purged;
    }
}
