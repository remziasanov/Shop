<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\Order;

/** DL-11: whether the mails of an order say that its delivery price is preliminary. No query while the features are off. */
final class DeliveryNotice
{
    public function __construct(private readonly DeliveryFeatures $features) {}

    public function preliminary(Order $order): bool
    {
        return $this->features->addressPriced() && $order->delivery?->price_confirmed === false;
    }
}
