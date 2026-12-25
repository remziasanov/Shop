<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\DeliveryPriceSource;
use App\Models\PickupPoint;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Parcel;
use App\Services\Sales\DeliveryOption;

/** What saving an editor form writes to `order_deliveries` (DL-13). */
final readonly class DeliveryPlan
{
    public function __construct(
        public DeliveryOption $option,
        public Destination $destination,
        public DeliveryPrice $quote,
        public ?Parcel $parcel,
        public DeliveryPriceSource $source,
        public bool $confirmed,
        /** A newly chosen pickup point; null keeps the one of the order. */
        public ?PickupPoint $point = null,
    ) {}
}
