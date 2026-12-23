<?php

declare(strict_types=1);

require_once __DIR__.'/payments.php';

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Orders\OrderService;
use App\Services\Orders\TrackingData;

/**
 * «Трек-номер отправления» on.
 *
 * @param  array<string, mixed>  $values
 */
function tracking(array $values = []): void
{
    desk(['tracking_enabled' => true, ...$values]);
}

/** An order in the status `confirmed`. */
function confirmedOrder(array $attributes = []): Order
{
    $order = paidOrder('1000.00', $attributes);

    return app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, editAdmin())->refresh();
}

function cdek(string $number = 'RA123456789RU'): TrackingData
{
    return new TrackingData('cdek', $number);
}

function setTracking(Order $order, TrackingData $data, bool $notify = false): Order
{
    return app(OrderService::class)->setTracking($order->id, (int) $order->refresh()->version, $data, editAdmin(), $notify)->refresh();
}

function ship(Order $order, ?TrackingData $data = null): Order
{
    app(OrderService::class)->changeStatus($order, OrderStatus::Shipped, editAdmin(), tracking: $data);

    return $order->refresh();
}
