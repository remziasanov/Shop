<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Settings\IntegrationSettings;
use App\Support\AtomicRateLimiter;
use Illuminate\Support\Facades\RateLimiter;

/**
 * API-10: per token and minute, `api_rate_per_minute` reads and half as many writes.
 */
final class ApiRateLimit
{
    /**
     * @return array{limit: int, remaining: int, retry_after: int|null}
     */
    public function hit(int $tokenId, bool $write): array
    {
        $reads = app(IntegrationSettings::class)->api_rate_per_minute;
        $limit = max(1, $write ? intdiv($reads, 2) : $reads);
        $key = ($write ? 'api-write-rate:' : 'api-read-rate:').$tokenId;
        $attempts = AtomicRateLimiter::hit($key, 60);

        return [
            'limit' => $limit,
            'remaining' => max(0, $limit - min($attempts, $limit)),
            'retry_after' => $attempts > $limit ? max(1, RateLimiter::availableIn($key)) : null,
        ];
    }
}
