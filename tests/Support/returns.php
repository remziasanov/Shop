<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;
use App\Support\Money;
use OpenSpout\Reader\XLSX\Reader;

/** @param  array<string, mixed>  $values */
function returnsOn(array $values = []): void
{
    warehouse(['returns_enabled' => true] + $values);
}

function returnAdmin(): User
{
    return User::factory()->admin()->create();
}

/**
 * A completed order. A line is [Product|null, qty, unit price in rubles, extra item attributes].
 *
 * @param  list<array{0: mixed, 1: int, 2: string, 3?: array<string, mixed>}>  $lines
 * @param  array<string, mixed>  $attributes
 */
function soldOrder(array $lines, array $attributes = []): Order
{
    $attributes += ['status' => OrderStatus::Completed, 'delivery_price' => '0.00', 'promo_discount' => '0.00', 'manual_discount' => '0.00', 'auto_discount' => '0.00'];
    $type = $attributes['type'] ?? OrderType::Order;
    unset($attributes['type']);

    $order = Order::factory()->{$type->value}()->create(['number' => 'T-'.fake()->unique()->numberBetween(1, 9999999)]);
    $sum = 0;

    foreach ($lines as $line) {
        [$product, $qty, $price] = $line;
        $extra = $line[3] ?? [];
        $total = Money::toRubles(Money::fromRubles($price) * $qty);
        $sum += Money::fromRubles($total);
        $factory = OrderItem::factory();
        $factory = $product === null ? $factory : $factory->forProduct($product, $qty);
        $factory->create($extra + ['order_id' => $order->id, 'qty' => $qty, 'price' => $price, 'total' => $total]);
    }

    $total = $sum - Money::fromRubles($attributes['auto_discount']) - Money::fromRubles($attributes['promo_discount'])
        - Money::fromRubles($attributes['manual_discount']) + Money::fromRubles($attributes['delivery_price']);
    $order->forceFill($attributes + ['items_total' => Money::toRubles($sum), 'total' => Money::toRubles($total), 'completed_at' => now()])->save();

    return $order->refresh();
}

/**
 * A draft returning the given quantities: position index => qty, or an array of line fields.
 *
 * @param  array<int, int|array<string, mixed>>  $lines
 * @param  array<string, mixed>  $data
 */
function draftReturn(Order $order, array $lines, array $data = [], ?User $user = null): OrderReturn
{
    $items = $order->items()->orderBy('id')->get();
    $input = [];

    foreach ($lines as $index => $line) {
        $input[] = ['order_item_id' => $items[$index]->id] + (is_array($line) ? $line : ['qty' => $line]);
    }

    return app(ReturnService::class)->create($order->id, $data + ['reason' => 'not_suitable', 'lines' => $input], $user ?? returnAdmin());
}

function postReturn(OrderReturn $return, ?User $user = null, ?RefundMark $refund = null, bool $notify = false): OrderReturn
{
    $return->refresh();

    return app(ReturnService::class)->post($return->id, (int) $return->order()->first()->version, $return->version, $user ?? returnAdmin(), $refund, $notify);
}

/** A posted return of the given quantities. */
function returned(Order $order, array $lines, array $data = [], ?User $user = null): OrderReturn
{
    $user ??= returnAdmin();

    return postReturn(draftReturn($order->refresh(), $lines, $data, $user), $user);
}

/**
 * The rows of a workbook by sheet name.
 *
 * @return array<string, list<list<mixed>>>
 */
function returnsXlsx(string $path): array
{
    $reader = new Reader;
    $reader->open($path);
    $sheets = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }

    $reader->close();

    return $sheets;
}
