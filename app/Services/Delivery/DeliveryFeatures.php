<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\DeliveryKind;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Settings\DeliverySettings;

/**
 * Which parts of TZ section 42 act right now (NF-126): a part needs its own switch and the switches of its parents.
 * Services, policies and views ask here, never the raw switches.
 */
final class DeliveryFeatures
{
    public function __construct(
        private readonly DeliverySettings $settings,
        private readonly CarrierManager $manager,
    ) {}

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

    /** DL-01: delivery services; needs the weight of the parcel (WD-01) and at least one driver. */
    public function carriers(): bool
    {
        return $this->settings->carriers_enabled && $this->dimensions() && $this->manager->hasDrivers();
    }

    /** DL-01, DL-04, DL-05: this service is switched on and can act. */
    public function carrier(CarrierCode $code): bool
    {
        return $this->carriers() && $this->manager->enabled($code);
    }

    /** PP-01: pickup points; needs the services. */
    public function pickup(): bool
    {
        return $this->settings->pickup_enabled && $this->carriers();
    }

    /** PP-08: the map behind the list of points; needs a key and the privacy policy to name it (NF-132). */
    public function pickupMap(): bool
    {
        return $this->pickup() && $this->settings->pickup_map_enabled && $this->settings->policy_updated && filled($this->settings->pickup_map_key);
    }

    /** DZ-03, DL-11: orders may be priced by an address (zones or delivery services). */
    public function addressPriced(): bool
    {
        return $this->zones() || $this->carriers();
    }

    /** A delivery method of this kind can be offered and accepted. */
    public function allows(DeliveryKind $kind): bool
    {
        return match ($kind) {
            DeliveryKind::Fixed => true,
            DeliveryKind::Zones => $this->zones(),
            DeliveryKind::Carrier => $this->carriers(),
        };
    }
}
