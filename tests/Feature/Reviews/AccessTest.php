<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';
require_once __DIR__.'/../../Support/phone_verification.php';

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ReviewAuthorMode;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Review;
use App\Models\User;
use App\Services\Reviews\ReviewEligibility;
use App\Services\Reviews\ReviewPurchases;
use App\Services\Reviews\ReviewViewerState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    Mail::fake();
});

function viewerState(object $test, string $html): string
{
    preg_match('/data-review-state="([a-z_]+)"/', $html, $m);

    return $m[1] ?? '';
}

// ------------------------------------------------------------------ RV-01

it('shows nothing and answers 404 while reviews are off (RV-01, NF-89)', function (): void {
    $product = sellable();
    publishedReview($product, 5, ['body' => 'МАРКЕРОТЗЫВА']);

    DB::enableQueryLog();
    $html = $this->get(route('product.show', $product->slug))->assertOk()->getContent();
    $queries = implode(' ', array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect($html)->not->toContain('id="reviews"', 'МАРКЕРОТЗЫВА', 'aggregateRating', 'data-card-rating', 'data-rating-link')
        ->and($queries)->not->toContain('"reviews"', '`reviews`');

    $this->get(route('reviews.fragment', $product->slug))->assertNotFound();
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertNotFound();
    $this->get(route('reviews.order', ['uuid' => 'x']))->assertNotFound();
    signInCustomer($this, makeCustomer());
    $this->get(route('customer.reviews'))->assertNotFound();
    expect($this->get(route('account'))->getContent())->not->toContain('data-reviews-link');

    $this->actingAs(User::factory()->admin()->create());
    expect(ReviewResource::canAccess())->toBeFalse();
    $this->get(ReviewResource::getUrl('index'))->assertForbidden();
});

it('shows the published reviews again when switched on again (RV-01)', function (): void {
    $product = sellable();
    publishedReview($product, 4, ['body' => 'МАРКЕРОТЗЫВА', 'author_name' => 'Анна П.']);
    reviewsOn();

    $this->get(route('product.show', $product->slug))->assertOk()->assertSee('МАРКЕРОТЗЫВА')->assertSee('Анна П.')->assertSee('id="reviews"', false);
});

// ------------------------------------------------------------------ RV-02, RV-17

it('lets only buyers write in the default mode (RV-02, RV-17)', function (): void {
    reviewsOn();
    $product = sellable();
    $url = route('product.show', $product->slug);

    expect(viewerState($this, $this->get($url)->getContent()))->toBe('login');
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertForbidden();

    $customer = signInCustomer($this, makeCustomer());
    expect(viewerState($this, $this->get($url)->getContent()))->toBe('need_purchase');
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertForbidden();

    boughtOrder($product, $customer);
    expect(viewerState($this, $this->get($url)->getContent()))->toBe('form');
});

it('lets any signed-in customer write in the «customers» mode (RV-02)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::Customers]);
    $product = sellable();

    expect(viewerState($this, $this->get(route('product.show', $product->slug))->getContent()))->toBe('login');
    $customer = signInCustomer($this, makeCustomer());
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertRedirect(route('product.show', $product->slug).'#reviews');

    $review = Review::query()->sole();
    expect($review->customer_id)->toBe($customer->id)->and($review->verified_purchase)->toBeFalse()->and($review->order_id)->toBeNull();
});

it('shows a guest the form only in the «verified contact» mode (RV-02)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::VerifiedContact]);
    $product = sellable();

    expect(viewerState($this, $this->get(route('product.show', $product->slug))->getContent()))->toBe('guest_form');
});

it('asks a confirmed phone when required and verification is on (RV-02)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::Customers, 'require_phone_verified' => true]);
    enablePhoneVerification();
    $product = sellable();
    signInCustomer($this, makeCustomer(['phone_verified_at' => null]));

    expect(viewerState($this, $this->get(route('product.show', $product->slug))->getContent()))->toBe('need_phone');
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertForbidden();
});

it('refuses staff and blocked customers (RV-02)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::Customers]);
    $product = sellable();

    $this->actingAs(User::factory()->admin()->create());
    expect(viewerState($this, $this->get(route('product.show', $product->slug))->getContent()))->toBe('none');
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertForbidden();
    auth('web')->logout();

    signInCustomer($this, makeCustomer(['is_blocked' => true]));
    $this->post(route('reviews.store', $product->slug), reviewBody())->assertForbidden();
    expect(Review::query()->count())->toBe(0);
});

// ------------------------------------------------------------------ RV-03

it('counts only completed orders and bought reservations, any variant of the card (RV-03)', function (): void {
    reviewsOn();
    $product = sellable();
    $customer = makeCustomer();
    $purchases = app(ReviewPurchases::class);

    boughtOrder($product, $customer, status: OrderStatus::Cancelled);
    boughtOrder($product, $customer, status: OrderStatus::Confirmed);
    boughtOrder($product, $customer, type: OrderType::Inquiry);
    $deleted = boughtOrder($product, $customer);
    $deleted->delete();
    boughtOrder(sellable(), $customer);
    boughtOrder($product, makeCustomer());
    expect($purchases->ofCustomer($customer, $product->id))->toBeNull();

    $reservation = boughtOrder($product, $customer, type: OrderType::Reservation);
    $reservation->items()->first()->forceFill(['variant_label' => 'Размер: M'])->save();
    expect($purchases->ofCustomer($customer, $product->id)?->variant_label)->toBe('Размер: M');
});

it('writes the purchase mark, order and variant at creation and keeps them (RV-03)', function (): void {
    reviewsOn();
    $product = sellable();
    $customer = signInCustomer($this, makeCustomer());
    $order = boughtOrder($product, $customer);
    $order->items()->first()->forceFill(['variant_label' => 'Размер: M'])->save();

    $this->post(route('reviews.store', $product->slug), reviewBody())->assertRedirect();
    $order->forceFill(['status' => OrderStatus::Cancelled])->save();

    $review = Review::query()->sole();
    expect($review->verified_purchase)->toBeTrue()->and($review->order_id)->toBe($order->id)->and($review->variant_label)->toBe('Размер: M');
});

it('decides the state of a customer with at most two queries (RV-17)', function (): void {
    reviewsOn();
    $product = sellable();
    $customer = signInCustomer($this, makeCustomer());
    boughtOrder($product, $customer);
    $this->get(route('product.show', $product->slug));
    $request = request();

    DB::enableQueryLog();
    $state = app(ReviewEligibility::class)->state($product, $request);
    $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/reviews|order_items/', $q['query']) === 1);
    DB::disableQueryLog();

    expect($state->kind)->toBe(ReviewViewerState::FORM)->and(count($queries))->toBeLessThanOrEqual(2);
});
