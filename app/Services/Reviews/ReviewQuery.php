<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\OrderStatus;
use App\Models\Review;
use App\Services\Catalog\CategoryTree;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * RV-12, RV-30: the conditions of the admin list, shared by the table and the export. All parameters are optional and
 * come from a client, so anything that is not a scalar is ignored.
 */
final class ReviewQuery
{
    /**
     * @param  Builder<Review>  $query
     * @param  array<string, mixed>  $params  status, rating, product_id, category_id, customer_id, with_photos,
     *                                        with_flags, without_reply, verified, cancelled_after, from, until, search
     * @return Builder<Review>
     */
    public static function apply(Builder $query, array $params): Builder
    {
        $params = array_filter($params, fn (mixed $value): bool => is_scalar($value) && $value !== '' && $value !== false);

        foreach (['status', 'rating', 'product_id', 'customer_id'] as $column) {
            if (isset($params[$column])) {
                $query->where('reviews.'.$column, $params[$column]);
            }
        }

        if (isset($params['category_id'])) {
            self::category($query, (int) $params['category_id']);
        }

        foreach (['with_photos', 'with_flags', 'without_reply', 'verified', 'cancelled_after'] as $flag) {
            if (isset($params[$flag])) {
                self::flag($query, $flag);
            }
        }

        foreach (['from' => '>=', 'until' => '<='] as $key => $operator) {
            if (isset($params[$key]) && ($day = self::day((string) $params[$key])) !== null) {
                $query->where('reviews.created_at', $operator, $key === 'from' ? $day->startOfDay() : $day->endOfDay());
            }
        }

        if (isset($params['search'])) {
            self::search($query, (string) $params['search']);
        }

        return $query;
    }

    /** @param  Builder<Review>  $query */
    public static function category(Builder $query, int $categoryId): void
    {
        $ids = app(CategoryTree::class)->descendantIds($categoryId);
        $query->whereHas('product', fn (Builder $product) => $product->whereIn('category_id', $ids));
    }

    /** @param  Builder<Review>  $query */
    public static function flag(Builder $query, string $flag): void
    {
        match ($flag) {
            'with_photos' => $query->whereHas('photos'),
            'with_flags' => $query->whereNotNull('reviews.flags'),
            'without_reply' => $query->whereNull('reviews.reply'),
            'verified' => $query->where('reviews.verified_purchase', true),
            // RV-03: the order was cancelled or deleted after the review.
            'cancelled_after' => $query->whereNotNull('reviews.order_id')->whereHas('order', fn (Builder $order) => $order->withTrashed()
                ->where(fn (Builder $q) => $q->where('status', OrderStatus::Cancelled->value)->orWhereNotNull('deleted_at'))),
            default => null,
        };
    }

    /** @param  Builder<Review>  $query */
    public static function search(Builder $query, string $term): void
    {
        $like = '%'.addcslashes(mb_substr(trim($term), 0, 100), '%_\\').'%';
        $query->where(fn (Builder $q) => $q->where('reviews.body', 'like', $like)
            ->orWhereHas('product', fn (Builder $product) => $product->withTrashed()
                ->where(fn (Builder $p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like))));
    }

    private static function day(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
