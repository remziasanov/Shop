<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';
require_once __DIR__.'/../../Support/discounts.php';
require_once __DIR__.'/../Wishlist/Support.php';

use App\Services\Catalog\CatalogVersion;
use App\Services\Discounts\DiscountRuleRepository;
use Illuminate\Support\Facades\DB;

/**
 * NF-92 (NF-02, NF-67): the pages with both features on. The counts with the switches off (8 / 10 / 16) are kept by
 * Stage27FoundationTest; the cart and the checkout with rules by Discounts\QueryBudgetTest.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function budgetQueries(object $test, string $url): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $test->get($url)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('keeps the product page with reviews, the form and the discount hints within 30 queries (NF-92)', function (): void {
    ['socks' => $socks] = scenario38();
    reviewsOn(['photos_enabled' => true]);
    foreach (range(1, 12) as $i) {
        publishedReview($socks, 1 + $i % 5);
    }
    $customer = signInCustomer($this, makeCustomer());
    boughtOrder($socks, $customer);
    $url = route('product.show', $socks->slug);
    $this->get($url)->assertOk()->assertSee('data-review-form', false)->assertSee('data-discount-hints', false);

    CatalogVersion::bump();
    app(DiscountRuleRepository::class)->bump();
    $cold = budgetQueries($this, $url);
    $warm = budgetQueries($this, $url);

    expect($cold)->toBeLessThanOrEqual(30)->and($warm)->toBeLessThanOrEqual($cold);
});

it('adds no query to the listings for the ratings and the discounts (RV-19, DS-16, NF-92)', function (string $page): void {
    $product = sellable(['name' => 'Термос дорожный']);
    publishedReview($product, 4);
    $url = match ($page) {
        'catalog' => route('catalog.category', $product->category->slug),
        'search' => route('search', ['q' => 'Термос']),
        'home' => route('home'),
        'favorites' => route('favorites'),
    };

    if ($page === 'favorites') {
        wlWithCookie($this, [$product->id]);
    }

    $product->forceFill(['is_featured' => true, 'is_new' => true])->save();
    $this->get($url)->assertOk();
    budgetQueries($this, $url);
    $off = budgetQueries($this, $url);

    reviewsOn();
    scenario38();
    CatalogVersion::bump();
    // The measured page shows the rating, so the comparison is not about a card without it.
    $this->get($url)->assertOk()->assertSee('data-card-rating', false);
    $off2 = budgetQueries($this, $url);

    expect($off2)->toBeLessThanOrEqual($off);
})->with(['catalog', 'search', 'home', 'favorites']);
