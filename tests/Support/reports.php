<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * @param  array<string, mixed>  $values
 */
function reportSettings(array $values = ['reports_enabled' => true]): OrderDeskSettings
{
    $settings = app(OrderDeskSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * A request with positions, created at the given moment. A line is [price in rubles, qty] or an array of item
 * attributes; totals follow the lines, the discounts and the delivery price.
 *
 * @param  list<array<int|string, mixed>>  $lines
 * @param  array<string, mixed>  $attributes
 */
function reportSale(array $lines = [['100.00', 1]], array $attributes = [], string $at = '2026-03-10 12:00:00'): Order
{
    $type = $attributes['type'] ?? OrderType::Order;
    $attributes += ['status' => OrderStatus::Confirmed, 'promo_discount' => '0.00', 'manual_discount' => '0.00', 'delivery_price' => '0.00'];
    unset($attributes['type']);
    $created = CarbonImmutable::parse($at, config('app.timezone'));

    $order = Order::factory()->{$type->value}()->create(['number' => 'T-'.fake()->unique()->numberBetween(1, 9999999)]);
    $sum = 0;

    foreach ($lines as $line) {
        $item = isset($line[0]) ? ['price' => $line[0], 'qty' => $line[1]] : $line;
        $item['total'] ??= Money::toRubles(Money::fromRubles($item['price']) * $item['qty']);
        $sum += Money::fromRubles($item['total']);
        OrderItem::factory()->create(['order_id' => $order->id] + $item);
    }

    $total = $sum - Money::fromRubles($attributes['promo_discount']) - Money::fromRubles($attributes['manual_discount'])
        + Money::fromRubles($attributes['delivery_price']);

    $order->forceFill($attributes + ['items_total' => Money::toRubles($sum), 'total' => Money::toRubles($total), 'created_at' => $created])->save();

    return $order->refresh();
}

function rebuildDay(string $day = '2026-03-10'): void
{
    app(SalesReportBuilder::class)->recalculate($day);
}

/**
 * @return array{orders: int, qty: int, goods: int, discount: int, delivery: int, revenue: int, costed: int, cost: int}
 */
function dayTotals(string $from = '2026-03-10', ?string $to = null): array
{
    return app(SalesReportQuery::class)->totals(ReportPeriod::make('custom', $from, $to ?? $from));
}
