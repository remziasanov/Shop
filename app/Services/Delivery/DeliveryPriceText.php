<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\DeliveryPriceSource;
use App\Models\Order;
use App\Support\Money;

/**
 * The delivery price of an order as the customer reads it: the sum, or «рассчитает менеджер» while an order priced by address has no
 * price yet (DZ-06, DL-09). Without zones and services nothing is loaded and the text is the sum, as before.
 */
final class DeliveryPriceText
{
    public static function for(Order $order): string
    {
        return self::pending($order) ?? Money::format(Money::fromRubles($order->delivery_price));
    }

    /** «Рассчитает менеджер» for an order whose price is still to be set, else null. */
    public static function pending(Order $order): ?string
    {
        return Money::fromRubles($order->delivery_price) === 0
            && app(DeliveryFeatures::class)->addressPriced()
            && $order->delivery?->price_source === DeliveryPriceSource::Manager
            && ! $order->delivery->price_confirmed
            ? __('delivery.checkout.manager_price')
            : null;
    }
}
