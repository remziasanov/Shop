<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewStatus;
use App\Models\Review;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * RV-09: a moderation decision outlives the author's delete. A review that was rejected, hidden or sent again and not
 * published leaves a mark (`review_marks`): the next review of that author for the product waits for moderation in every mode
 * and is the single resubmission; once that is used no further one is taken. Callers hold the product lock.
 */
final class ReviewMarks
{
    private const TABLE = 'review_marks';

    /**
     * Before the author's delete. A published review carries a positive decision: it leaves no mark, and one consumed on
     * the way to it goes, so an honest author may write again.
     */
    public function keep(Review $review): void
    {
        $account = $review->customer_id === null ? null : ReviewKeys::customer($review->customer_id);
        $key = ['product_id' => $review->product_id, 'author_key' => $account ?? $review->author_key];

        if ($review->status === ReviewStatus::Published) {
            $this->of($review->product_id, array_values(array_unique([$key['author_key'], $review->author_key])))->delete();

            return;
        }

        if (! $review->resubmitted && ! in_array($review->status, [ReviewStatus::Rejected, ReviewStatus::Hidden], true)) {
            return;
        }

        DB::table(self::TABLE)->insertOrIgnore($key + ['resubmission_used' => $review->resubmitted, 'created_at' => now()]);

        if ($review->resubmitted) {
            DB::table(self::TABLE)->where($key)->update(['resubmission_used' => true]);
        }
    }

    /**
     * @param  list<string>  $keys  every key of the person
     * @return bool|null whether the resubmission is used; null without a mark
     */
    public function used(int $productId, array $keys): ?bool
    {
        $marks = $this->of($productId, $keys)->pluck('resubmission_used');

        return $marks->isEmpty() ? null : $marks->contains(fn (mixed $used): bool => (bool) $used);
    }

    /**
     * @param  list<string>  $keys
     */
    public function consume(int $productId, array $keys): void
    {
        $this->of($productId, $keys)->update(['resubmission_used' => true]);
    }

    /**
     * RV-29: the marks of a deleted account.
     *
     * @param  list<string>  $keys
     */
    public function forget(array $keys): void
    {
        DB::table(self::TABLE)->whereIn('author_key', $keys)->delete();
    }

    /**
     * @param  list<string>  $keys
     */
    private function of(int $productId, array $keys): Builder
    {
        return DB::table(self::TABLE)->where('product_id', $productId)->whereIn('author_key', $keys);
    }
}
