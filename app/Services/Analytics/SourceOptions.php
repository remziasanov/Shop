<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\Order;
use Illuminate\Contracts\Cache\Repository;

/**
 * AN-18: the values of the «Источник» filter of the request list: the 50 most frequent `utm_source` of the last 90 days,
 * cached for 10 minutes.
 */
final class SourceOptions
{
    public const CACHE_KEY = 'orders.utm_sources';

    public function __construct(private readonly Repository $cache) {}

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        /** @var list<string> $sources */
        $sources = $this->cache->remember(self::CACHE_KEY, now()->addMinutes(10), fn (): array => Order::query()
            ->whereNotNull('utm_source')
            ->where('created_at', '>=', now()->subDays(90))
            ->groupBy('utm_source')
            ->orderByRaw('count(*) desc')
            ->orderBy('utm_source')
            ->limit(50)
            ->pluck('utm_source')
            ->all());

        return array_combine($sources, $sources);
    }
}
