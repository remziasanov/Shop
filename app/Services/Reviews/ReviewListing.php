<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewStatus;
use App\Models\Product;
use App\Models\Review;
use App\Services\Catalog\CatalogVersion;
use App\Settings\ReviewSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * RV-16, RV-18, RV-21: the published reviews of a product as plain arrays in the file cache, keyed by the catalog
 * version and the same for every customer group. A warm cache costs no query; a cold one three (reviews, photos,
 * distribution), a further page two.
 *
 * @phpstan-type Item array{id: int, author: string, date: string, iso: string, rating: int, verified: bool, variant: string|null, body: string|null, photos: list<array{path: string, thumb: string, width: int, height: int}>, reply: string|null, reply_date: string|null}
 */
final class ReviewListing
{
    public const PER_PAGE = 10;

    private const CACHE_TTL = 21600;

    public const SORTS = ['new', 'high', 'low'];

    public function __construct(private readonly ReviewSettings $settings) {}

    public static function summaryKey(int $productId): string
    {
        return 'reviews:'.$productId.':'.CatalogVersion::current();
    }

    /**
     * The summary and the first page of the default order.
     *
     * @return array{count: int, sum: int, distribution: array<int, int>, items: list<Item>, more: bool}
     */
    public function summary(Product $product): array
    {
        $count = (int) $product->reviews_count;
        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

        if ($count < 1) {
            return ['count' => 0, 'sum' => 0, 'distribution' => $distribution, 'items' => [], 'more' => false];
        }

        /** @var array{distribution: array<int, int>, items: list<Item>} $cached */
        $cached = Cache::remember(self::summaryKey($product->id), self::CACHE_TTL, function () use ($product, $distribution): array {
            $rows = $this->published($product->id)->selectRaw('rating, count(*) as total')->groupBy('rating')->toBase()->get();

            foreach ($rows as $row) {
                $distribution[(int) $row->rating] = (int) $row->total;
            }

            return ['distribution' => $distribution, 'items' => $this->items($this->ordered($product->id, 'new', 1, self::PER_PAGE))];
        });

        return [
            'count' => $count,
            'sum' => (int) $product->rating_sum,
            'distribution' => $cached['distribution'],
            'items' => $cached['items'],
            'more' => $count > count($cached['items']),
        ];
    }

    /**
     * A page of the fragment (RV-18); a page past the end is empty. Nothing empty is cached and unknown values count as
     * the defaults, so the addresses of a visitor cannot fill the file cache.
     *
     * @return array{items: list<Item>, more: bool}
     */
    public function page(Product $product, string $sort, ?int $rating, bool $photosOnly, int $page): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'new';
        $rating = $rating !== null && $rating >= 1 && $rating <= 5 ? $rating : null;

        if ($page < 1 || ($page - 1) * self::PER_PAGE >= (int) $product->reviews_count) {
            return ['items' => [], 'more' => false];
        }

        $key = 'reviews:'.$product->id.':'.$sort.':'.($rating ?? 0).':'.(int) $photosOnly.':'.$page.':'.CatalogVersion::current();

        /** @var array{items: list<Item>, more: bool}|null $cached */
        $cached = Cache::get($key);

        if ($cached !== null) {
            return $cached;
        }

        // One row more than a page tells whether there is a next one.
        $reviews = $this->ordered($product->id, $sort, $page, self::PER_PAGE + 1, $rating, $photosOnly);
        $result = ['items' => $this->items($reviews->take(self::PER_PAGE)), 'more' => $reviews->count() > self::PER_PAGE];

        if ($result['items'] !== []) {
            Cache::put($key, $result, self::CACHE_TTL);
        }

        return $result;
    }

    /**
     * @return Builder<Review>
     */
    private function published(int $productId): Builder
    {
        return Review::query()->where('reviews.product_id', $productId)->where('reviews.status', ReviewStatus::Published->value);
    }

    /**
     * @return Collection<int, Review>
     */
    private function ordered(int $productId, string $sort, int $page, int $limit, ?int $rating = null, bool $photosOnly = false): Collection
    {
        $query = $this->published($productId)
            ->when($rating !== null, fn (Builder $q) => $q->where('reviews.rating', $rating))
            ->when($photosOnly, fn (Builder $q) => $q->whereHas('photos'));

        if ($sort === 'high' || $sort === 'low') {
            $query->orderBy('reviews.rating', $sort === 'high' ? 'desc' : 'asc');
        } elseif ($this->settings->photos_first) {
            $query->orderByRaw('CASE WHEN reviews.body IS NOT NULL AND EXISTS (SELECT 1 FROM review_photos WHERE review_photos.review_id = reviews.id) THEN 0 ELSE 1 END');
        }

        return $query->orderByDesc('reviews.published_at')->orderByDesc('reviews.id')
            ->offset(($page - 1) * self::PER_PAGE)->limit($limit)->get();
    }

    /**
     * @param  Collection<int, Review>  $reviews
     * @return list<Item>
     */
    private function items(Collection $reviews): array
    {
        if ($reviews->isEmpty()) {
            return [];
        }

        $reviews->load('photos');

        return array_values($reviews->map(fn (Review $review): array => [
            'id' => $review->id,
            'author' => $review->author_name,
            'date' => (string) ($review->published_at ?? $review->created_at)?->format('d.m.Y'),
            'iso' => (string) ($review->published_at ?? $review->created_at)?->format('Y-m-d'),
            'rating' => $review->rating,
            'verified' => $review->verified_purchase,
            'variant' => $review->variant_label,
            'body' => $review->body,
            'photos' => array_values($review->photos->map(fn ($photo): array => [
                'path' => $photo->path, 'thumb' => $photo->thumb_path, 'width' => $photo->width, 'height' => $photo->height,
            ])->all()),
            'reply' => $review->reply,
            'reply_date' => $review->replied_at?->format('d.m.Y'),
        ])->all());
    }
}
