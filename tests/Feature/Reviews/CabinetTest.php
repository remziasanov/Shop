<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Enums\ReviewRequestConsent;
use App\Models\Review;
use App\Models\ReviewRequestOptout;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    reviewsOn(['requests_enabled' => true]);
    $this->customer = signInCustomer($this, makeCustomer());
});

it('lists own reviews with status and reason, and products waiting for a rating (RV-22)', function (): void {
    $reviewed = sellable(['name' => 'Оцененный товар']);
    $waiting = sellable(['name' => 'Ждущий товар']);
    $hidden = sellable(['name' => 'Спрятанный товар', 'is_active' => false]);

    foreach ([$reviewed, $waiting, $hidden] as $product) {
        boughtOrder($product, $this->customer);
    }

    Review::factory()->rejected()->create(['product_id' => $reviewed->id, 'customer_id' => $this->customer->id, 'author_key' => 'c:'.$this->customer->id]);
    Review::factory()->published()->create(['body' => 'ЧУЖОЙОТЗЫВ']);

    $this->get(route('customer.reviews'));
    DB::enableQueryLog();
    $html = $this->get(route('customer.reviews'))->assertOk()->getContent();
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(15);
    DB::disableQueryLog();

    expect($html)->toContain('Оцененный товар', 'Ждущий товар', 'Отклонён', 'Повтор', 'Ждут оценки')
        ->not->toContain('Спрятанный товар', 'ЧУЖОЙОТЗЫВ')
        ->and(substr_count($html, 'data-waiting'))->toBe(1);
});

it('is in the cabinet menu and links the positions of a completed order (RV-22)', function (): void {
    $product = sellable();
    $order = boughtOrder($product, $this->customer);

    $this->get(route('account'))->assertSee('data-reviews-link', false);
    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertSee('data-order-review', false)->assertSee('Оставить отзыв');

    Review::factory()->create(['product_id' => $product->id, 'customer_id' => $this->customer->id, 'author_key' => 'c:'.$this->customer->id]);
    $this->get(route('customer.orders.show', $order->uuid))->assertSee('Ваш отзыв');
});

it('saves the reminder switch (RV-27)', function (): void {
    $this->post(route('customer.reviews.reminders'), ['remind' => '1'])->assertRedirect();
    expect($this->customer->refresh()->review_requests)->toBeTrue();

    $this->post(route('customer.reviews.reminders'), [])->assertRedirect();
    expect($this->customer->refresh()->review_requests)->toBeFalse();
});

it('shows the default of the shop without a choice and stores none until it is changed (RV-22, RV-27)', function (ReviewRequestConsent $mode, bool $default): void {
    reviewsOn(['requests_enabled' => true, 'request_consent' => $mode]);
    $html = $this->get(route('customer.reviews'))->getContent();
    expect(preg_match('~name="remind" value="1"\s+checked~', $html))->toBe((int) $default);

    $this->post(route('customer.reviews.reminders'), $default ? ['remind' => '1'] : [])->assertRedirect();
    expect($this->customer->refresh()->review_requests)->toBeNull()->and(ReviewRequestOptout::query()->count())->toBe(0);

    $this->post(route('customer.reviews.reminders'), $default ? [] : ['remind' => '1'])->assertRedirect();
    expect($this->customer->refresh()->review_requests)->toBe(! $default)
        ->and(ReviewRequestOptout::query()->count())->toBe($default ? 1 : 0);
})->with([[ReviewRequestConsent::OptIn, false], [ReviewRequestConsent::OptOut, true]]);
