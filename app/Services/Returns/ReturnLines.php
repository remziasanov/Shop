<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Enums\StockDocumentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleAllocator;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * What is left of the positions of an order and what a return may still give back (RT-02…RT-05, RT-11). Reads only.
 */
final class ReturnLines
{
    public function __construct(
        private readonly ReturnAmounts $amounts,
        private readonly BundleAllocator $allocator,
        private readonly WarehouseSettings $settings,
    ) {}

    /** RT-02: a completed order or a picked up reservation that is not deleted. */
    public function isReturnable(Order $order): bool
    {
        return ! $order->trashed()
            && in_array($order->type, [OrderType::Order, OrderType::Reservation], true)
            && $order->status === OrderStatus::Completed;
    }

    /**
     * RT-05: every position of the order with what is left of it, in the order of the order; a bundle line by its
     * components (BN-42). `$excluded` is a posted return left out of the figures.
     *
     * @return array<int|string, ReturnLineState> by {@see ReturnLineState::keyOf()}
     */
    public function lineStates(Order $order, ?int $excluded = null): array
    {
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $posted = $this->postedSums($order->id, $excluded);
        $nets = $this->amounts->nets($order, $items);
        $components = $this->componentsOf($items);
        $gone = $this->gone($items);
        $goneParts = $this->gone($components);
        $states = [];

        foreach ($items as $item) {
            if ($item->is_bundle && $item->components->isNotEmpty()) {
                // BN-43: the net amount of the line, split between its components in proportion to their shares.
                $shares = $this->allocator->allocate($nets[$item->id], array_values($item->components->map(
                    fn (OrderItemComponent $part): array => ['base' => Money::fromRubles($part->amount), 'units' => $part->qty],
                )->all()));

                foreach ($item->components->values() as $position => $part) {
                    $key = ReturnLineState::keyOf($item->id, $part->id);
                    $states[$key] = new ReturnLineState(
                        $item,
                        $posted[$key]['qty'] ?? 0,
                        $shares[$position],
                        $posted[$key]['calculated'] ?? 0,
                        $goneParts[$part->id],
                        $part,
                    );
                }

                continue;
            }

            $states[$item->id] = new ReturnLineState(
                $item,
                $posted[$item->id]['qty'] ?? 0,
                $nets[$item->id],
                $posted[$item->id]['calculated'] ?? 0,
                $gone[$item->id],
            );
        }

        return $states;
    }

    /** RT-11: the delivery price that is not yet returned by other posted returns, kopecks. */
    public function deliveryLeft(Order $order, ?int $excluded = null): int
    {
        $query = OrderReturn::query()->where('order_id', $order->id)->where('status', StockDocumentStatus::Posted->value);

        if ($excluded !== null) {
            $query->whereKeyNot($excluded);
        }

        $returned = 0;

        foreach ($query->pluck('delivery_refund') as $value) {
            $returned += Money::fromRubles((string) $value);
        }

        return max(0, Money::fromRubles($order->delivery_price) - $returned);
    }

    /** RT-04: what a line of this reason does with the goods by default. */
    public function defaultDisposition(ReturnReason $reason): ReturnDisposition
    {
        return ReturnDisposition::tryFrom((string) ($this->settings->returns_dispositions[$reason->value] ?? '')) ?? ReturnDisposition::Restock;
    }

    /**
     * Whether nothing of the order is left after these quantities come back.
     *
     * @param  array<int|string, ReturnLineState>  $states
     * @param  array<int|string, int>  $returning  quantity by {@see ReturnLineState::keyOf()}
     */
    public function returnsAll(array $states, array $returning): bool
    {
        foreach ($states as $key => $state) {
            if (($returning[$key] ?? 0) < $state->available()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Collection<int, OrderReturnItem>  $lines
     * @return array<int|string, int> quantity by {@see ReturnLineState::keyOf()}
     */
    public function quantities(Collection $lines): array
    {
        $quantities = [];

        foreach ($lines as $line) {
            $key = ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id);
            $quantities[$key] = ($quantities[$key] ?? 0) + $line->qty;
        }

        return $quantities;
    }

    /**
     * @return array<int|string, array{qty: int, calculated: int}> by {@see ReturnLineState::keyOf()}, over the posted
     *                                                             returns of the order
     */
    public function postedSums(int $orderId, ?int $excluded = null): array
    {
        $query = OrderReturnItem::query()
            ->join('order_returns', 'order_returns.id', '=', 'order_return_items.return_id')
            ->where('order_returns.order_id', $orderId)
            ->where('order_returns.status', StockDocumentStatus::Posted->value);

        if ($excluded !== null) {
            $query->where('order_returns.id', '!=', $excluded);
        }

        $sums = [];

        foreach ($query->toBase()->get(['order_return_items.order_item_id as item', 'order_return_items.order_item_component_id as part', 'order_return_items.qty', 'order_return_items.calc_amount']) as $row) {
            $id = ReturnLineState::keyOf((int) $row->item, $row->part === null ? null : (int) $row->part);
            $sums[$id] ??= ['qty' => 0, 'calculated' => 0];
            $sums[$id]['qty'] += (int) $row->qty;
            $sums[$id]['calculated'] += Money::fromRubles((string) $row->calc_amount);
        }

        return $sums;
    }

    /**
     * BN-32: loads the snapshots of the bundle lines (one query, none without a bundle) and returns their rows.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, OrderItem>  $items
     * @return Collection<int, OrderItemComponent>
     */
    public function componentsOf(\Illuminate\Database\Eloquent\Collection $items): Collection
    {
        $bundles = $items->filter(fn (OrderItem $item): bool => $item->is_bundle);

        if ($bundles->isNotEmpty()) {
            $bundles->load('components');
        }

        /** @var Collection<int, OrderItemComponent> $rows */
        $rows = new Collection($bundles->flatMap(fn (OrderItem $item): array => $item->components->all())->values()->all());

        return $rows;
    }

    /**
     * RT-05: whether the unit of a position is gone from the catalogue (deleted product or variant).
     *
     * @param  Collection<int, OrderItem>|Collection<int, OrderItemComponent>|\Illuminate\Database\Eloquent\Collection<int, OrderItem>  $items  positions or components
     * @return array<int, bool> by their id
     */
    private function gone(Collection $items): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        $products = Product::query()->whereIn('id', $items->pluck('product_id')->filter()->unique()->all())->pluck('id')->flip();
        $variants = ProductVariant::query()->whereIn('id', $items->pluck('variant_id')->filter()->unique()->all())->pluck('id')->flip();
        $gone = [];

        foreach ($items as $item) {
            $gone[$item->id] = $item->product_id === null || ! $products->has($item->product_id)
                || ($item->variant_id !== null ? ! $variants->has($item->variant_id) : $item->variant_label !== null);
        }

        return $gone;
    }
}
