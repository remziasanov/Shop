<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Enums\DeliveryKind;
use App\Enums\ZoneMiss;
use App\Services\Delivery\CarrierRule;
use App\Services\Delivery\DeliveryPricing;

/**
 * A delivery / pickup method from the sales settings. Money is in kopecks (D-009).
 */
final readonly class DeliveryOption
{
    public function __construct(
        public string $key,
        public string $name,
        public ?string $description,
        public int $price,
        public ?int $freeFrom,
        public bool $requiresAddress,
        /** DZ-02: how the price is calculated; a row without it is `fixed`. */
        public DeliveryKind $kind = DeliveryKind::Fixed,
        /** DZ-06: a zones method outside every zone. */
        public ZoneMiss $zoneMiss = ZoneMiss::Hide,
        /** DL-06: the service, its kind of delivery and price rules of a carrier method. */
        public ?CarrierRule $carrier = null,
    ) {}

    /**
     * Price of a `fixed` method for the given items total: free from the "free from" amount (SF-45). Every caller goes
     * through {@see DeliveryPricing}, which prices the other kinds.
     */
    public function priceFor(int $itemsTotal): int
    {
        if ($this->freeFrom !== null && $itemsTotal >= $this->freeFrom) {
            return 0;
        }

        return $this->price;
    }
}
