<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewStatus;
use Illuminate\Support\Facades\DB;

/**
 * RV-15: `products.reviews_count` and `rating_sum`, of the published reviews only.
 *
 * Writers call {@see lock()} first in their transaction and {@see refresh()} after their change: two parallel
 * publications of one product are serialized by the product row, and the aggregate is read with a lock, so it sees the
 * other transaction's committed rows. The columns are written without model events and without `updated_at` (nothing
 * goes to IndexNow, the price history or the feed).
 */
final class ReviewRatings
{
    public const RECOUNT_BATCH = 500;

    public function lock(int $productId): void
    {
        DB::table('products')->where('id', $productId)->lockForUpdate()->first(['id']);
    }

    public function refresh(int $productId): void
    {
        $row = DB::table('reviews')
            ->where('product_id', $productId)
            ->where('status', ReviewStatus::Published->value)
            ->selectRaw('count(*) as reviews_count, coalesce(sum(rating), 0) as rating_sum')
            ->sharedLock()
            ->first();

        DB::table('products')->where('id', $productId)->update([
            'reviews_count' => (int) ($row->reviews_count ?? 0),
            'rating_sum' => (int) ($row->rating_sum ?? 0),
        ]);
    }

    /**
     * `shop:reviews --recount`: every product, in batches.
     *
     * @return int products processed
     */
    public function recountAll(): int
    {
        $processed = 0;
        $lastId = 0;

        do {
            $ids = DB::table('products')->where('id', '>', $lastId)->orderBy('id')->limit(self::RECOUNT_BATCH)->pluck('id');

            foreach ($ids as $id) {
                DB::transaction(function () use ($id): void {
                    $this->lock((int) $id);
                    $this->refresh((int) $id);
                }, 3);
                $processed++;
                $lastId = (int) $id;
            }
        } while ($ids->count() === self::RECOUNT_BATCH);

        return $processed;
    }
}
