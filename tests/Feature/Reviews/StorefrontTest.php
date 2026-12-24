<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Models\Review;
use App\Models\ReviewPhoto;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Reviews\ReviewListing;
use App\Services\Reviews\ReviewModeration;
use App\Services\Reviews\ReviewRatings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    reviewsOn();
    $this->product = sellable();
});

/** @return list<string> the queries on the review tables made by the callback */
function reviewQueries(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $queries = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => preg_match('/["`](reviews|review_photos)["`]/', $q) === 1));
    DB::disableQueryLog();

    return $queries;
}

it('shows the summary, distribution, review, verified mark, variant and reply (RV-16)', function (): void {
    publishedReview($this->product, 5, ['author_name' => 'Анна П.', 'verified_purchase' => true, 'variant_label' => 'Размер: M', 'body' => str_repeat('Очень хорошо. ', 60), 'reply' => 'Спасибо за отзыв', 'replied_at' => now()]);
    publishedReview($this->product, 4, ['author_name' => 'Борис', 'body' => 'Нормально']);

    $html = $this->get(route('product.show', $this->product->slug))->assertOk()->getContent();

    expect($html)->toContain('Анна П.', 'Покупка подтверждена', 'Размер: M', 'Ответ магазина', 'Спасибо за отзыв', 'Читать полностью', '2 отзыва', '4,5', 'data-rating-link', 'Оценка 5 из 5')
        ->and($html)->toContain(str_repeat('Очень хорошо. ', 3));
});

it('says there are no reviews and omits the rating of a product without them (RV-15, RV-16)', function (): void {
    $html = $this->get(route('product.show', $this->product->slug))->getContent();

    expect($html)->toContain('Отзывов пока нет')->not->toContain('data-rating-link', 'data-card-rating');
});

it('sorts, filters and pages the fragment (RV-18)', function (): void {
    foreach (range(1, 12) as $i) {
        publishedReview($this->product, $i <= 6 ? 5 : 2, ['author_name' => 'Автор'.$i, 'published_at' => now()->subMinutes(100 - $i), 'body' => 'Текст']);
    }

    ReviewPhoto::factory()->create(['review_id' => Review::query()->where('author_name', 'Автор1')->value('id')]);
    $url = fn (array $query = []): string => route('reviews.fragment', ['slug' => $this->product->slug] + $query);
    $names = fn (string $html): array => preg_match_all('/data-review-author>([^<]+)</', $html, $m) ? $m[1] : [];

    $first = $this->get($url())->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    expect($names($first->getContent()))->toHaveCount(10)->and($names($first->getContent())[0])->toBe('Автор12')->and($first->getContent())->toContain('data-more');
    expect($names($this->get($url(['page' => 2]))->getContent()))->toBe(['Автор2', 'Автор1']);
    expect(trim($this->get($url(['page' => 9]))->getContent()))->toBe('');
    expect($names($this->get($url(['sort' => 'low']))->getContent())[0])->toBe('Автор12')
        ->and($names($this->get($url(['sort' => 'high']))->getContent())[0])->toBe('Автор6')
        ->and($names($this->get($url(['rating' => 5]))->getContent()))->toHaveCount(6)
        ->and($names($this->get($url(['photos' => 1]))->getContent()))->toBe(['Автор1'])
        ->and($names($this->get($url(['sort' => 'DROP', 'rating' => '9', 'page' => '-1']))->getContent()))->toHaveCount(10);

    reviewsOn(['photos_first' => true]);
    CatalogVersion::bump();
    expect($names($this->get($url())->getContent())[0])->toBe('Автор1');
});

it('costs no review query on a warm cache and at most three on a cold one (RV-21, NF-92)', function (): void {
    publishedReview($this->product);
    CatalogVersion::bump();
    $url = route('product.show', $this->product->slug);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get($url)->assertOk();
    $total = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($total)->toBeLessThanOrEqual(30);
    expect(reviewQueries(fn () => $this->get($url)))->toBe([]);
    CatalogVersion::bump();
    expect(count(reviewQueries(fn () => $this->get($url))))->toBeLessThanOrEqual(3);

    CatalogVersion::bump();
    $this->get(route('reviews.fragment', $this->product->slug));
    CatalogVersion::bump();
    expect(count(reviewQueries(fn () => $this->get(route('reviews.fragment', $this->product->slug)))))->toBeLessThanOrEqual(2);
});

it('stays within the budget for a signed-in buyer with the form (NF-92)', function (): void {
    publishedReview($this->product);
    $customer = signInCustomer($this, makeCustomer());
    boughtOrder($this->product, $customer);
    $this->get(route('product.show', $this->product->slug));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(route('product.show', $this->product->slug))->assertOk()->assertSee('data-review-form', false);
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(30);
    DB::disableQueryLog();
});

it('shows the rating line in every card variant from the product columns (RV-19)', function (): void {
    publishedReview($this->product, 4);

    foreach (['c1', 'c2', 'c3', 'c4', 'c5', 'c6'] as $variant) {
        expect(file_get_contents(resource_path('views/storefront/partials/cards/'.$variant.'.blade.php')))->toContain("@include('storefront.partials.rating')");
    }

    $category = route('catalog.category', $this->product->category->slug);
    expect($this->get($category)->getContent())->toContain('data-card-rating', '1 отзыв');
    expect(reviewQueries(fn () => $this->get($category)))->toBe([]);

    reviewsOn(['show_rating_in_listings' => false]);
    CatalogVersion::bump();
    expect($this->get($category)->getContent())->not->toContain('data-card-rating');
});

it('drops the cached block when a review is published or hidden (RV-21)', function (): void {
    $url = route('product.show', $this->product->slug);
    $this->get($url);
    $admin = User::factory()->admin()->create();
    $review = Review::factory()->create(['product_id' => $this->product->id, 'body' => 'НОВЫЙОТЗЫВ']);

    app(ReviewModeration::class)->publish($review, $admin);
    $this->get($url)->assertSee('НОВЫЙОТЗЫВ');
    app(ReviewModeration::class)->hide($review, $admin, 'Повтор');
    $this->get($url)->assertDontSee('НОВЫЙОТЗЫВ');
    expect(app(ReviewRatings::class))->not->toBeNull();
});

it('caches no page past the end and no key for unknown values (RV-18, RV-21)', function (): void {
    publishedReview($this->product);
    CatalogVersion::bump();
    $listing = app(ReviewListing::class);
    $key = fn (string $sort, int $rating, int $page): string => 'reviews:'.$this->product->id.':'.$sort.':'.$rating.':0:'.$page.':'.CatalogVersion::current();

    expect($listing->page($this->product, 'new', null, false, 2))->toBe(['items' => [], 'more' => false])
        ->and(Cache::has($key('new', 0, 2)))->toBeFalse();
    $listing->page($this->product, 'evil', 99, false, 1);
    expect(Cache::has($key('evil', 99, 1)))->toBeFalse()->and(Cache::has($key('new', 0, 1)))->toBeTrue();
    // Nothing matches the filter: nothing is stored.
    $listing->page($this->product, 'new', 1, false, 1);
    expect(Cache::has($key('new', 1, 1)))->toBeFalse();
});
