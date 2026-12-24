<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Review;
use App\Services\Reviews\ReviewQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * RV-30: reviews to .xlsx by the filters of the admin list. No e-mail or phone of an author; the order number only for
 * a requester who sees requests (`order_number`, set by ExportManager).
 */
final class ReviewsExporter
{
    public const MAX_ROWS = 20000;

    private const CHUNK = 500;

    /**
     * @param  array<string, mixed>  $params
     * @return Builder<Review>
     */
    public function query(array $params): Builder
    {
        return ReviewQuery::apply(Review::query(), $params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function count(array $params): int
    {
        return $this->query($params)->count();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function export(array $params, string $path): int
    {
        $numbers = ($params['order_number'] ?? false) === true;
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $book->sheet(__('reviews.export.sheet'), [1 => 17, 2 => 17, 3 => 18, 4 => 16, 5 => 40, 6 => 24, 8 => 60, 10 => 18, 14 => 50]);
            $book->header(array_map(fn (string $key): string => __('reviews.export.columns.'.$key), [
                'created_at', 'published_at', 'status', 'sku', 'product', 'variant', 'rating', 'text', 'photos', 'author', 'verified',
                ...($numbers ? ['order'] : []),
                'reject_reason', 'reply', 'replied_at', 'moderator',
            ]));

            $this->query($params)
                ->with(['product' => fn ($query) => $query->withTrashed(), 'moderatedBy:id,name', ...($numbers ? ['order' => fn ($query) => $query->withTrashed()] : [])])
                ->withCount('photos')
                ->chunkById(self::CHUNK, function ($reviews) use ($book, $numbers, &$rows): void {
                    foreach ($reviews as $review) {
                        /** @var Review $review */
                        $book->row([
                            $review->created_at?->format('d.m.Y H:i'),
                            $review->published_at?->format('d.m.Y H:i'),
                            $review->status->label(),
                            $review->product->sku,
                            $review->product->name,
                            $review->variant_label,
                            $review->rating,
                            $review->body,
                            (int) $review->getAttribute('photos_count'),
                            $review->author_name,
                            $review->verified_purchase ? __('reviews.export.yes') : __('reviews.export.no'),
                            ...($numbers ? [$review->order?->number] : []),
                            $review->reject_reason,
                            $review->reply,
                            $review->replied_at?->format('d.m.Y H:i'),
                            $review->moderatedBy?->name,
                        ]);
                        $rows++;
                    }
                }, 'reviews.id', 'id');
        } finally {
            $book->close();
        }

        return $rows;
    }
}
