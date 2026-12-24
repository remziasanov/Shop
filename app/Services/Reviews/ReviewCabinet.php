<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * RV-22: the data of «Мои отзывы» and of the review links of an order card.
 */
final class ReviewCabinet
{
    public const WAITING_LIMIT = 20;

    public const REVIEWS_LIMIT = 100;

    /**
     * @return Collection<int, Review>
     */
    public function reviews(Customer $customer): Collection
    {
        return Review::query()->where('customer_id', $customer->id)->with(['product' => fn ($query) => $query->withTrashed(), 'photos'])
            ->orderByDesc('id')->limit(self::REVIEWS_LIMIT)->get();
    }

    /**
     * Products of completed orders without a review, the newest first; hidden products are left out.
     *
     * @return Collection<int, Product>
     */
    public function waiting(Customer $customer): Collection
    {
        $ids = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.customer_id', $customer->id)
            ->where('orders.status', OrderStatus::Completed->value)
            ->whereIn('orders.type', [OrderType::Order->value, OrderType::Reservation->value])
            ->whereNull('orders.deleted_at')
            ->whereNotNull('order_items.product_id')
            ->whereNotIn('order_items.product_id', Review::query()->where('author_key', ReviewKeys::customer($customer))->select('product_id'))
            ->groupBy('order_items.product_id')
            ->orderByRaw('max(orders.id) desc')
            // Some may be hidden from the group: take a reserve.
            ->limit(self::WAITING_LIMIT * 2)
            ->select('order_items.product_id', DB::raw('max(orders.id) as last_order'))
            ->pluck('order_items.product_id');

        if ($ids->isEmpty()) {
            return new Collection;
        }

        $products = Product::query()->storefront()->whereKey($ids->all())->with('mainImage')->get()->keyBy('id');

        return new Collection($ids->map(fn ($id): ?Product => $products->get((int) $id))->filter()->take(self::WAITING_LIMIT)->values()->all());
    }

    /**
     * RV-22: per product of a completed order, whether the customer has a review already.
     *
     * @return array<int, array{slug: string, reviewed: bool}> by product id
     */
    public function orderMarks(Customer $customer, Order $order): array
    {
        if ($order->status !== OrderStatus::Completed || $order->type === OrderType::Inquiry) {
            return [];
        }

        $ids = $order->items->pluck('product_id')->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $visible = Product::query()->storefront()->whereKey($ids->all())->pluck('slug', 'id');
        $reviewed = Review::query()->where('author_key', ReviewKeys::customer($customer))->whereIn('product_id', $ids->all())->pluck('product_id')->flip();
        $marks = [];

        foreach ($visible as $id => $slug) {
            $marks[(int) $id] = ['slug' => (string) $slug, 'reviewed' => $reviewed->has($id)];
        }

        return $marks;
    }
}
