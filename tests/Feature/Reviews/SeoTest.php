<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Models\Review;
use App\Services\Catalog\CatalogVersion;

beforeEach(function (): void {
    reviewsOn();
    $this->product = sellable();
});

/** @return list<array<string, mixed>> */
function jsonLd(string $html): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);

    return array_map(fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $m[1]);
}

it('marks up the rating and up to five reviews of published only (RV-20)', function (): void {
    foreach (range(1, 7) as $i) {
        publishedReview($this->product, $i === 1 ? 1 : 4, ['author_name' => 'Автор'.$i, 'body' => str_repeat('д', 700), 'published_at' => now()->subMinutes($i), 'reply' => 'ОТВЕТМАГАЗИНА', 'replied_at' => now()]);
    }

    Review::factory()->create(['product_id' => $this->product->id, 'body' => 'НАПРОВЕРКЕ']);
    $blocks = jsonLd($this->get(route('product.show', $this->product->slug))->getContent());
    $product = collect($blocks)->firstWhere('@type', 'Product');

    expect($product['aggregateRating'])->toMatchArray(['ratingValue' => '3.6', 'reviewCount' => 7, 'bestRating' => 5, 'worstRating' => 1])
        ->and($product['review'])->toHaveCount(5)
        ->and(mb_strlen($product['review'][0]['reviewBody']))->toBeLessThanOrEqual(501)
        ->and(json_encode($product, JSON_UNESCAPED_UNICODE))->not->toContain('ОТВЕТМАГАЗИНА', 'НАПРОВЕРКЕ');
});

it('omits the markup when switched off or below the threshold (RV-20)', function (array $settings): void {
    publishedReview($this->product);
    reviewsOn($settings);

    expect($this->get(route('product.show', $this->product->slug))->getContent())->not->toContain('aggregateRating', '"Review"');
})->with([[['json_ld_enabled' => false]], [['json_ld_min_reviews' => 2]]]);

it('marks up nothing in listings, the home page and the organization (RV-20)', function (): void {
    publishedReview($this->product);
    CatalogVersion::bump();

    foreach ([route('home'), route('catalog.index'), route('catalog.category', $this->product->category->slug)] as $url) {
        expect($this->get($url)->getContent())->not->toContain('aggregateRating');
    }
});
