<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Services\Access\CatalogAccess;
use App\Services\Customers\CustomerAnonymizer;
use Illuminate\Support\Collection;

/**
 * RV-04, RV-26: which order may be rated by its link and which of its products still wait for a review.
 */
final class ReviewOrderPage
{
    public function __construct(private readonly CatalogAccess $access) {}

    /** A completed, not anonymized order inside the term of the link, or null (the page answers 404). */
    public function order(string $uuid): ?Order
    {
        $order = Order::query()->where('uuid', $uuid)->first();

        return $order !== null && $this->rateable($order) ? $order : null;
    }

    public function rateable(Order $order): bool
    {
        return in_array($order->type, [OrderType::Order, OrderType::Reservation], true)
            && $order->status === OrderStatus::Completed
            && $order->completed_at !== null
            && $order->completed_at->copy()->addDays(ReviewLinks::ORDER_LINK_DAYS)->isFuture()
            && $order->customer_name !== CustomerAnonymizer::DELETED_NAME;
    }

    /**
     * The products of the order a guest may see, in the order of the lines.
     *
     * @return Collection<int, Product>
     */
    public function products(Order $order): Collection
    {
        $ids = OrderItem::query()->where('order_id', $order->id)->whereNotNull('product_id')->orderBy('id')->pluck('product_id')->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $products = Product::query()->visibleTo($this->access->guest())->whereKey($ids->all())->with('mainImage')->get()->keyBy('id');

        return $ids->map(fn ($id): ?Product => $products->get((int) $id))->filter()->values();
    }

    /**
     * Products of the order with no review of the author (the account and the contact keys).
     *
     * @return Collection<int, Product>
     */
    public function openProducts(Order $order): Collection
    {
        $products = $this->products($order);
        $keys = $this->authorKeys($order);

        if ($products->isEmpty() || $keys === []) {
            return collect();
        }

        $reviewed = Review::query()->whereIn('author_key', $keys)->whereIn('product_id', $products->pluck('id')->all())->pluck('product_id')->all();

        return $products->reject(fn (Product $product): bool => in_array($product->id, $reviewed, true))->values();
    }

    /**
     * @return list<string>
     */
    public function authorKeys(Order $order): array
    {
        return array_values(array_filter([
            $order->customer_id === null ? null : ReviewKeys::customer($order->customer_id),
            ReviewKeys::email($order->customer_email),
            ReviewKeys::phone($order->customer_phone),
        ]));
    }
}
