<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Settings\ReviewSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/sales.php';
require_once __DIR__.'/customers.php';

/** @param  array<string, mixed>  $values */
function reviewsOn(array $values = []): ReviewSettings
{
    $settings = app(ReviewSettings::class);

    foreach (array_merge(['enabled' => true], $values) as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * A completed order (or bought reservation) with one line of the product.
 *
 * @param  array<string, mixed>  $attributes
 */
function boughtOrder(Product $product, ?Customer $customer = null, array $attributes = [], OrderType $type = OrderType::Order, OrderStatus $status = OrderStatus::Completed): Order
{
    $order = Order::factory()->{$type->value}()->create(['customer_email' => $customer?->email ?? 'buyer@example.com']);
    $order->forceFill(array_merge([
        'customer_id' => $customer?->id,
        'status' => $status,
        'completed_at' => $status === OrderStatus::Completed ? now() : null,
    ], $attributes))->save();
    OrderItem::factory()->forProduct($product)->create(['order_id' => $order->id]);

    return $order;
}

/** A published review counted in the product rating. */
function publishedReview(Product $product, int $rating = 5, array $attributes = []): Review
{
    $review = Review::factory()->published()->create(array_merge(['product_id' => $product->id, 'rating' => $rating], $attributes));
    $product->newQuery()->whereKey($product->id)->toBase()->update([
        'reviews_count' => Review::query()->where('product_id', $product->id)->where('status', 'published')->count(),
        'rating_sum' => (int) Review::query()->where('product_id', $product->id)->where('status', 'published')->sum('rating'),
    ]);
    $product->refresh();

    return $review;
}

/**
 * The body of the review form.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reviewBody(array $overrides = []): array
{
    return array_merge(['rating' => 5, 'body' => 'Отличный чайник, всё работает.', 'consent' => '1', 'website' => '', 'form_token' => formToken()], $overrides);
}

function photoFile(int $width = 800, int $height = 600, string $name = 'photo.jpg'): UploadedFile
{
    Storage::fake('public');

    return UploadedFile::fake()->image($name, $width, $height);
}
