<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Reports\ManualDiscountAllocator;
use App\Support\Money;

/**
 * RT-10: what was actually paid for the positions of an order and what a returned part of a position is worth, in
 * integer kopecks. The net amounts add up to the «Товары» figure of the sales report (RP-04), so a fully returned order
 * equals it to the kopeck.
 */
final class ReturnAmounts
{
    public function __construct(private readonly ManualDiscountAllocator $allocator) {}

    /**
     * Net amount of every position: its total less the automatic discount, the promo code, the points and its share of
     * the manual discount of the order.
     *
     * @param  iterable<OrderItem>  $items
     * @return array<int, int> item id => kopecks
     */
    public function nets(Order $order, iterable $items): array
    {
        $bases = [];

        foreach ($items as $item) {
            $bases[$item->id] = Money::fromRubles((string) $item->total) - Money::fromRubles($item->auto_discount) - Money::fromRubles($item->promo_discount)
                - Money::fromRubles($item->points_discount ?? '0');
        }

        $goods = max(0, Money::fromRubles((string) $order->items_total) - Money::fromRubles($order->auto_discount)
            - Money::fromRubles($order->promo_discount) - Money::fromRubles((string) $order->manual_discount)
            - Money::fromRubles($order->points_discount ?? '0'));
        $shares = $this->allocator->allocate($bases, array_sum($bases) - $goods);
        $nets = [];

        foreach ($bases as $id => $base) {
            $nets[$id] = max(0, $base - $shares[$id]);
        }

        return $nets;
    }

    /**
     * The calculated amount of `$qty` units: the average paid price rounded down; the last unit of the position takes
     * what is left of the net amount after the calculated (not the reduced) amounts of the earlier posted returns.
     *
     * @param  int  $returned  units already in posted returns
     * @param  int  $calculated  sum of the calculated amounts of those returns
     */
    public function calculate(int $net, int $itemQty, int $returned, int $qty, int $calculated): int
    {
        if ($returned + $qty >= $itemQty) {
            return max(0, $net - $calculated);
        }

        // bcmath: the product of an amount and a quantity is not bounded by 64 bits.
        return (int) bcdiv(bcmul((string) $net, (string) $qty), (string) $itemQty, 0);
    }
}
