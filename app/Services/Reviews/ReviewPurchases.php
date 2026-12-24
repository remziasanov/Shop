<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Customers\EmailNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * RV-03: «bought» — a completed order or a bought reservation (status «completed») that is not deleted and has a line
 * with the product card (any variant). The answer is the latest matching line.
 */
final class ReviewPurchases
{
    public function ofCustomer(Customer $customer, int $productId): ?OrderItem
    {
        return $this->latest($productId, fn (Builder $orders): Builder => $orders->where('orders.customer_id', $customer->id));
    }

    /** A purchase of a guest who proved the address: the requests with that e-mail. */
    public function ofEmail(string $email, int $productId): ?OrderItem
    {
        $normalized = EmailNormalizer::normalize($email);

        if ($normalized === null) {
            return null;
        }

        $sqlite = DB::connection()->getDriverName() === 'sqlite';

        return $this->latest($productId, fn (Builder $orders): Builder => $sqlite
            ? $orders->whereRaw('orders.customer_email = ? COLLATE NOCASE', [$normalized])
            : $orders->where('orders.customer_email', $normalized));
    }

    public function ofOrder(Order $order, int $productId): ?OrderItem
    {
        return $this->latest($productId, fn (Builder $orders): Builder => $orders->where('orders.id', $order->id));
    }

    /**
     * @param  \Closure(Builder<Order>): Builder<Order>  $owner
     */
    private function latest(int $productId, \Closure $owner): ?OrderItem
    {
        $orders = $owner(Order::query()->whereIn('orders.type', [OrderType::Order->value, OrderType::Reservation->value])
            ->where('orders.status', OrderStatus::Completed->value));

        return OrderItem::query()
            ->where('order_items.product_id', $productId)
            ->whereIn('order_items.order_id', $orders->select('orders.id'))
            ->orderByDesc('order_items.order_id')
            ->orderByDesc('order_items.id')
            ->first();
    }
}
