<?php

declare(strict_types=1);

namespace App\Enums;

/** DZ-02: where a delivery price came from. */
enum DeliveryPriceSource: string
{
    case Fixed = 'fixed';
    case Zone = 'zone';
    case Carrier = 'carrier';
    case CarrierCached = 'carrier_cached';
    case Fallback = 'fallback';
    case Manager = 'manager';
    case Free = 'free';

    public function label(): string
    {
        return __('delivery.source.'.$this->value);
    }
}
