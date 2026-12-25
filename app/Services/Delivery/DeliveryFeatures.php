<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\DeliveryKind;
use App\Settings\DeliverySettings;

/**
 * Which parts of TZ section 42 act right now (NF-126): a part needs its own switch and the switches of its parents.
 * Services, policies and views ask here, never the raw switches.
 */
final class DeliveryFeatures
{
    public function __construct(private readonly DeliverySettings $settings) {}

    /** WD-01: weight and dimensions. */
    public function dimensions(): bool
    {
        return $this->settings->dimensions_enabled;
    }

    /** DZ-01: zones and tariffs. */
    public function zones(): bool
    {
        return $this->settings->zones_enabled;
    }

    /** DL-01: delivery services; needs the weight of the parcel (WD-01). */
    public function carriers(): bool
    {
        return $this->settings->carriers_enabled && $this->dimensions();
    }

    /** A delivery method of this kind can be offered and accepted. */
    public function allows(DeliveryKind $kind): bool
    {
        return match ($kind) {
            DeliveryKind::Fixed => true,
            DeliveryKind::Zones => $this->zones(),
            // Carrier methods are offered from part 2 on (DL-06).
            DeliveryKind::Carrier => false,
        };
    }
}
