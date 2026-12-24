<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\Stock\StockService;
use App\Services\Warehouse\StocktakeService;
use App\Settings\WarehouseSettings;

function stocktaking(bool $enabled = true, bool $openOrders = true): WarehouseSettings
{
    $settings = app(WarehouseSettings::class);
    $settings->stocktaking_enabled = $enabled;
    $settings->stocktaking_include_open_orders = $openOrders;
    $settings->save();

    return $settings;
}

function startStocktake(User $user, array $data = []): Stocktake
{
    return app(StocktakeService::class)->create($data, $user);
}

function stocktakeLine(Stocktake $stocktake, Product|ProductVariant $unit): ?StocktakeItem
{
    return $stocktake->items()
        ->when($unit instanceof ProductVariant, fn ($query) => $query->where('variant_id', $unit->id), fn ($query) => $query->where('product_id', $unit->id)->whereNull('variant_id'))
        ->first();
}

function count_(Stocktake $stocktake, Product|ProductVariant $unit, ?int $qty, User $user): void
{
    app(StocktakeService::class)->setCounted($stocktake, (int) stocktakeLine($stocktake, $unit)?->id, $qty, $user);
}

/**
 * An order that has taken stock, in the given status.
 */
function takingOrder(Product $product, int $qty, OrderStatus $status = OrderStatus::New, ?ProductVariant $variant = null, OrderType $type = OrderType::Order): Order
{
    $order = Order::factory()->{$type->value}()->create();
    ($variant === null ? OrderItem::factory()->forProduct($product, $qty) : OrderItem::factory()->forVariant($variant, $qty))->create(['order_id' => $order->id]);
    $order = $order->load('items');

    if ($type === OrderType::Order) {
        app(StockService::class)->deductForOrder($order);
    } else {
        app(StockService::class)->holdForReservation($order);
    }

    $order->status = $status;
    $order->save();

    return $order;
}
