<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\OrderStatus;
use App\Enums\ReviewAuthorMode;
use App\Enums\ReviewStatus;
use App\Enums\VerificationPurpose;
use App\Mail\CustomerCodeMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Models\Order;
use App\Models\Review;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Orders\OrderService;
use App\Services\Reviews\ReviewLinks;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    Mail::fake();
    $this->product = sellable(['name' => 'Чайник эмалированный']);
});

function guestOrder(object $test, array $attributes = []): Order
{
    return boughtOrder($test->product, null, array_merge(['customer_email' => 'guest@example.com', 'customer_name' => 'Пётр Иванов', 'delivery_address' => 'СЕКРЕТНЫЙАДРЕС'], $attributes));
}

it('opens the signed page of a completed order with names and photos only (RV-04, NF-93)', function (): void {
    reviewsOn();
    $order = guestOrder($this);

    $this->get(ReviewLinks::order($order))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('Чайник эмалированный')
        ->assertDontSee([$order->number, 'СЕКРЕТНЫЙАДРЕС', 'guest@example.com', (string) $order->customer_phone, 'Пётр']);
});

it('answers 404 for a bad, expired or unusable link (RV-04)', function (): void {
    reviewsOn();
    $order = guestOrder($this);
    $url = ReviewLinks::order($order);

    $this->get(route('reviews.order', $order->uuid))->assertNotFound();
    $this->get(str_replace($order->uuid, guestOrder($this)->uuid, $url))->assertNotFound();

    $order->forceFill(['status' => OrderStatus::Cancelled])->save();
    $this->get($url)->assertNotFound();
    $order->forceFill(['status' => OrderStatus::Completed, 'customer_name' => CustomerAnonymizer::DELETED_NAME])->save();
    $this->get($url)->assertNotFound();
    $order->forceFill(['customer_name' => 'Пётр'])->save();
    $this->travel(91)->days();
    $this->get($url)->assertNotFound();
});

it('saves a guest review by the link as a verified purchase of the order contact (RV-04, RV-09)', function (): void {
    reviewsOn();
    $order = guestOrder($this);
    $url = ReviewLinks::order($order);

    $this->post($url, reviewBody(['product_id' => $this->product->id]))->assertRedirect()->assertSessionHas('review_status');
    $review = Review::query()->sole();
    expect($review->customer_id)->toBeNull()->and($review->author_key)->toStartWith('e:')->and($review->author_name)->toBe('Пётр И.')
        ->and($review->verified_purchase)->toBeTrue()->and($review->order_id)->toBe($order->id)->and($review->notify_email)->toBe('guest@example.com');

    $this->post($url, reviewBody(['product_id' => $this->product->id]))->assertSessionHasErrors('review');
    $this->post($url, reviewBody(['product_id' => sellable()->id]))->assertSessionHasErrors('review');
    expect(Review::query()->count())->toBe(1);
});

it('writes under the account when the signed-in visitor is the buyer (RV-04)', function (): void {
    reviewsOn();
    $customer = signInCustomer($this, makeCustomer(['email' => 'guest@example.com']));
    $order = guestOrder($this);

    $this->post(ReviewLinks::order($order), reviewBody(['product_id' => $this->product->id]));
    expect(Review::query()->sole()->author_key)->toBe('c:'.$customer->id);
});

it('mails a guest about the completed order with the link while reviews are on only (RV-04)', function (): void {
    Queue::fake();
    $order = guestOrder($this, ['status' => OrderStatus::Completed]);

    expect(OrderStatusChangedCustomerMail::shouldNotify(OrderStatus::Completed, $order))->toBeFalse();

    reviewsOn();
    expect(OrderStatusChangedCustomerMail::shouldNotify(OrderStatus::Completed, $order))->toBeTrue()
        ->and(OrderStatusChangedCustomerMail::shouldNotify(OrderStatus::Completed, guestOrder($this, ['customer_email' => null])))->toBeFalse();

    $html = (new OrderStatusChangedCustomerMail($order, OrderStatus::Completed))->render();
    expect($html)->toContain('/reviews/order/'.$order->uuid);

    $account = boughtOrder($this->product, makeCustomer());
    expect(OrderStatusChangedCustomerMail::shouldNotify(OrderStatus::Completed, $account))->toBeFalse()
        ->and(app(OrderService::class))->not->toBeNull();
});

it('saves a guest review only after the right code, with the photos of the code page (RV-05)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::VerifiedContact, 'photos_enabled' => true]);
    boughtOrder($this->product, null, ['customer_email' => 'fresh@example.com']);

    $this->post(route('reviews.store', $this->product->slug), reviewBody(['name' => 'Мария Сидорова', 'email' => 'Fresh@Example.com']))
        ->assertRedirect(route('reviews.confirm', $this->product->slug));
    expect(Review::query()->count())->toBe(0);
    $code = lastSentCode(VerificationPurpose::Review);

    $this->get(route('reviews.confirm', $this->product->slug))->assertOk()->assertSee('fresh@example.com');
    $this->post(route('reviews.confirm.store', $this->product->slug), ['code' => $code === '000000' ? '111111' : '000000'])->assertSessionHasErrors('review');
    expect(Review::query()->count())->toBe(0);

    $this->post(route('reviews.confirm.store', $this->product->slug), ['code' => $code, 'photos' => [photoFile()]])
        ->assertRedirect(route('product.show', $this->product->slug).'#reviews')->assertSessionHasNoErrors();

    $review = Review::query()->sole();
    expect($review->status)->toBe(ReviewStatus::Pending)->and($review->author_name)->toBe('Мария С.')
        ->and($review->verified_purchase)->toBeTrue()->and($review->photos)->toHaveCount(1)->and($review->notify_email)->toBe('fresh@example.com');
    // One confirmation, one review.
    $this->get(route('reviews.confirm', $this->product->slug))->assertRedirect();
    Mail::assertQueued(CustomerCodeMail::class, 1);
});

it('accepts no photos before the confirmation and needs a contact (RV-05)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::VerifiedContact, 'photos_enabled' => true]);

    $this->post(route('reviews.store', $this->product->slug), reviewBody(['name' => 'Мария']))->assertSessionHasErrors('review');
    $this->post(route('reviews.store', $this->product->slug), reviewBody(['name' => 'Мария', 'email' => 'm@example.com', 'photos' => [photoFile()]]))->assertRedirect();
    expect(Storage::disk('public')->allFiles('reviews'))->toBe([]);
});

it('refuses a blocked account that confirms as a guest (RV-02, RV-05)', function (): void {
    reviewsOn(['author_mode' => ReviewAuthorMode::VerifiedContact]);
    makeCustomer(['email' => 'blocked@example.com', 'is_blocked' => true]);

    $this->post(route('reviews.store', $this->product->slug), reviewBody(['name' => 'Мария', 'email' => 'blocked@example.com']))->assertSessionHasErrors('review');
    Mail::assertNothingQueued();
});

it('keeps robots away from the signed pages (RV-04)', function (): void {
    expect($this->get('/robots.txt')->getContent())->not->toContain('/reviews/');

    reviewsOn();
    expect($this->get('/robots.txt')->getContent())->toContain('Disallow: /reviews/');
});

it('takes no review by the order link for the address of a blocked account (RV-02, RV-04)', function (): void {
    reviewsOn();
    makeCustomer(['email' => 'guest@example.com', 'is_blocked' => true]);
    $order = guestOrder($this);

    $this->post(ReviewLinks::order($order), reviewBody(['product_id' => $this->product->id]))->assertNotFound();
    expect(Review::query()->count())->toBe(0);
});
