<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';

use App\Enums\CategoryAccessMode;
use App\Enums\StorefrontSection;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockSubscription;
use App\Models\WishlistItem;
use App\Services\Catalog\CatalogVersion;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Wishlist\WishlistService;
use Illuminate\Support\Facades\DB;

/**
 * WL-02, WL-04, WL-09, NF-69: favorites of a signed-in customer live in `wishlist_items`.
 */
beforeEach(function (): void {
    $this->customer = signInCustomer($this, makeCustomer());
});

it('adds and removes rows of the own list only and answers ids newest first', function (): void {
    [$first, $second] = [sellable(), sellable()];
    $stranger = WishlistItem::factory()->create(['product_id' => $first->id]);

    $this->postJson(route('favorites.toggle'), ['product_id' => $first->id])
        ->assertOk()->assertExactJson(['ids' => [$first->id], 'count' => 1, 'added' => true])
        ->assertCookieMissing('shop_wl');
    $this->postJson(route('favorites.toggle'), ['product_id' => $second->id])
        ->assertExactJson(['ids' => [$second->id, $first->id], 'count' => 2, 'added' => true]);

    nextRequest();
    $response = $this->getJson(route('favorites.state'))->assertOk()->assertExactJson(['ids' => [$second->id, $first->id], 'count' => 2]);
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    $this->postJson(route('favorites.toggle'), ['product_id' => $first->id])
        ->assertExactJson(['ids' => [$second->id], 'count' => 1, 'added' => false]);

    // CA-28: the other customer keeps the row.
    expect(WishlistItem::query()->whereKey($stranger->id)->exists())->toBeTrue()
        ->and($this->customer->wishlistItems()->pluck('product_id')->all())->toBe([$second->id]);
});

it('stops at 200 products (WL-02, WL-04)', function (): void {
    $products = Product::factory()->count(WishlistService::CUSTOMER_LIMIT)->create();

    foreach ($products as $product) {
        WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => $product->id]);
    }

    $this->postJson(route('favorites.toggle'), ['product_id' => sellable()->id])
        ->assertStatus(422)->assertJson(['message' => 'В избранном уже 200 товаров — уберите лишние']);
    $this->postJson(route('favorites.toggle'), ['product_id' => $products[0]->id])->assertOk()->assertJson(['count' => 199]);
});

it('keeps the row of a product that became hidden but does not show or count it (WL-06)', function (): void {
    $category = Category::factory()->create();
    $visible = sellable(['name' => 'Видимый товар']);
    $later = sellable(['category_id' => $category->id, 'name' => 'Скрытый товар']);

    foreach ([$visible, $later] as $product) {
        WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => $product->id]);
    }

    $group = $this->customer->group;
    $group->forceFill(['category_access_mode' => CategoryAccessMode::AllExcept])->save();
    $group->categories()->sync([$category->id]);
    CatalogVersion::bump();

    $this->getJson(route('favorites.state'))->assertExactJson(['ids' => [$visible->id], 'count' => 1]);
    nextRequest();
    $this->get(route('favorites'))->assertOk()->assertSee('Видимый товар')->assertDontSee('Скрытый товар');
    $this->postJson(route('favorites.toggle'), ['product_id' => $later->id])->assertOk()->assertJson(['added' => false]);
    $this->postJson(route('favorites.toggle'), ['product_id' => $later->id])->assertNotFound();
});

it('answers /favorites/state with at most 2 queries on a warm cache (NF-67)', function (): void {
    WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => sellable()->id]);
    $this->getJson(route('favorites.state'))->assertOk();
    nextRequest();

    DB::enableQueryLog();
    $this->getJson(route('favorites.state'))->assertOk()->assertJson(['count' => 1]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($queries))->toBeLessThanOrEqual(2);
});

it('cascades with the product and with the customer', function (): void {
    $product = sellable();
    WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => $product->id]);

    $product->forceDelete();
    expect(WishlistItem::query()->count())->toBe(0);

    WishlistItem::factory()->create(['customer_id' => $this->customer->id]);
    $this->customer->delete();
    expect(WishlistItem::query()->count())->toBe(0);
});

it('is erased by the anonymization, the others are kept (NF-69)', function (): void {
    WishlistItem::factory()->create(['customer_id' => $this->customer->id]);
    $other = WishlistItem::factory()->create();

    app(CustomerAnonymizer::class)->anonymize($this->customer);

    expect(WishlistItem::query()->pluck('id')->all())->toBe([$other->id]);
});

it('erases the stock subscriptions of the account and of its address too (NF-69)', function (): void {
    StockSubscription::factory()->create(['customer_id' => $this->customer->id]);
    StockSubscription::factory()->create(['email' => mb_strtoupper($this->customer->email)]);
    $other = StockSubscription::factory()->create();

    app(CustomerAnonymizer::class)->anonymize($this->customer);

    expect(StockSubscription::query()->pluck('id')->all())->toBe([$other->id]);
});

it('counts only what the customer can see towards the limit and its message', function (): void {
    foreach (Product::factory()->count(WishlistService::CUSTOMER_LIMIT - 1)->create() as $product) {
        WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => $product->id]);
    }

    WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => sellable(['is_active' => false])->id]);

    $this->postJson(route('favorites.toggle'), ['product_id' => sellable()->id])->assertOk()->assertJson(['count' => 200]);
    $this->postJson(route('favorites.toggle'), ['product_id' => sellable()->id])
        ->assertStatus(422)->assertJson(['message' => 'В избранном уже 200 товаров — уберите лишние']);
});

it('closes the state to a group without the catalog section (WL-01)', function (): void {
    WishlistItem::factory()->create(['customer_id' => $this->customer->id]);
    $this->customer->group->forceFill(['visible_sections' => [StorefrontSection::Search]])->save();
    CatalogVersion::bump();

    $this->getJson(route('favorites.state'))->assertNotFound();
});

it('sends a page past the end to the last one instead of the empty state (WL-06)', function (): void {
    foreach (Product::factory()->count(25)->create() as $product) {
        WishlistItem::factory()->create(['customer_id' => $this->customer->id, 'product_id' => $product->id]);
    }

    $this->get(route('favorites', ['page' => 9]))->assertRedirect(route('favorites', ['page' => 2]));
    $this->customer->wishlistItems()->orderBy('id')->limit(1)->delete();
    $this->get(route('favorites', ['page' => 2]))->assertRedirect(route('favorites'));
});

it('marks the list of the page with its owner, differently for another customer', function (): void {
    preg_match('/data-wl-owner="([0-9a-f]{16})"/', (string) $this->get('/')->getContent(), $first);
    nextRequest();
    signInCustomer($this, makeCustomer());
    preg_match('/data-wl-owner="([0-9a-f]{16})"/', (string) $this->get('/')->getContent(), $second);

    expect($first[1] ?? null)->not->toBeNull()->and($second[1] ?? null)->not->toBeNull()->not->toBe($first[1]);
});
