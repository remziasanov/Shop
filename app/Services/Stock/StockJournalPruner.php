<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\StocktakeStatus;
use App\Models\StockMovement;
use App\Models\Stocktake;
use App\Settings\WarehouseSettings;
use Carbon\CarbonInterface;

/**
 * SJ-16 (D-276): the retention of the stock journal. Ids are picked in chunks of 1 000 and deleted by primary key (no
 * DELETE … LIMIT), at most 15 seconds and 50 000 rows a run; the rest waits for the next night. While a stocktake is
 * not posted, rows newer than its snapshot stay.
 */
final class StockJournalPruner
{
    public const CHUNK_SIZE = 1000;

    public const MAX_SECONDS = 15;

    public const MAX_ROWS = 50000;

    public function __construct(private readonly WarehouseSettings $settings) {}

    public function countOlderThan(int $months): int
    {
        return StockMovement::query()->where('created_at', '<', now()->subMonths($months))->count();
    }

    public function prune(float $deadline): int
    {
        $months = $this->settings->journal_retention_months;

        if ($months <= 0) {
            return 0;
        }

        $cutoff = $this->cutoff($months);
        $deadline = min($deadline, microtime(true) + self::MAX_SECONDS);
        $deleted = 0;

        while ($deleted < self::MAX_ROWS && microtime(true) < $deadline) {
            $ids = StockMovement::query()->where('created_at', '<', $cutoff)
                ->orderBy('created_at')->orderBy('id')
                ->limit(min(self::CHUNK_SIZE, self::MAX_ROWS - $deleted))
                ->pluck('id')->all();

            if ($ids === []) {
                break;
            }

            $deleted += StockMovement::query()->whereKey($ids)->delete();
        }

        return $deleted;
    }

    private function cutoff(int $months): CarbonInterface
    {
        $cutoff = now()->subMonths($months);
        $open = Stocktake::query()->where('status', '!=', StocktakeStatus::Posted->value)->orderBy('id')->first();
        $since = $open === null ? null : ($open->snapshot_at ?? $open->created_at);

        return $since !== null && $since->lt($cutoff) ? $since : $cutoff;
    }
}
