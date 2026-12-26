<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;

/**
 * LP-25, NF-150: activation and expiry of lots for every account that needs it, in batches within a time budget,
 * resuming where the previous run stopped. Nothing, not even a query, while points are off or were never used.
 */
final class LoyaltyMaintenance
{
    public const CURSOR_KEY = 'loyalty.points.cursor';

    public const BATCH = 200;

    public const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltyLedger $ledger,
        private readonly Repository $cache,
    ) {}

    /**
     * @return array{enabled: bool, settled: int}
     */
    public function run(?float $deadline = null): array
    {
        if (! $this->features->enabled() || ! $this->features->used()) {
            return ['enabled' => false, 'settled' => 0];
        }

        $deadline ??= microtime(true) + self::BUDGET_SECONDS;
        $cursor = (int) $this->cache->get(self::CURSOR_KEY, 0);
        $settled = 0;

        do {
            $now = now();
            $ids = DB::table('loyalty_lots')->whereNull('closed_at')
                ->where(fn ($query) => $query->where(fn ($due) => $due->whereNull('activated_at')->where('available_at', '<=', $now))->orWhere('expires_at', '<', $now))
                ->where('customer_id', '>', $cursor)
                ->groupBy('customer_id')->orderBy('customer_id')->limit(self::BATCH)
                ->pluck('customer_id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach ($ids as $id) {
                $this->settle($id);
                $settled++;
                $cursor = $id;

                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }

            // The end of the list: the next run starts over.
            if (count($ids) < self::BATCH) {
                $cursor = 0;

                break;
            }
        } while (microtime(true) < $deadline);

        $this->cache->forever(self::CURSOR_KEY, $cursor);

        return ['enabled' => true, 'settled' => $settled];
    }

    private function settle(int $customerId): void
    {
        DB::transaction(function () use ($customerId): void {
            $book = $this->ledger->open($customerId);

            if ($book !== null) {
                $this->ledger->save($book);
            }
        }, 3);
    }
}
