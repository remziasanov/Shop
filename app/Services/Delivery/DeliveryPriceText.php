<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\DeliveryPriceSource;
use App\Models\Order;
use App\Support\Money;

/**
 * The delivery price of an order as the customer reads it: the sum, or «рассчитает менеджер» while a zones order has no
 * price yet (DZ-06). Without zones nothing is loaded and the text is the sum, as before.
 */
final class DeliveryPriceText
{
    public static function for(Order $order): string
    {
        $price = Money::fromRubles($order->delivery_price);

        return $price === 0 && app(DeliveryFeatures::class)->zones() && $order->delivery?->price_source === DeliveryPriceSource::Manager
            ? __('delivery.checkout.manager_price')
            : Money::format($price);
    }
}
