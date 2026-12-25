<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCheckResult;
use App\Enums\CarrierCode;
use App\Enums\DeliveryKind;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Settings\DeliverySettings;
use App\Settings\OrderDeskSettings;

/**
 * Which parts of TZ section 42 act right now (NF-126): a part needs its own switch and the switches of its parents.
 * Services, policies and views ask here, never the raw switches.
 */
final class DeliveryFeatures
{
    public function __construct(
        private readonly DeliverySettings $settings,
        private readonly CarrierManager $manager,
        private readonly OrderDeskSettings $desk,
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

    /**
     * SH-01: shipments need the services, the tracking number of orders (TR-01) and the supplemented privacy policy
     * (NF-132).
     */
    public function shipments(): bool
    {
        return $this->settings->shipments_enabled && $this->settings->policy_updated && $this->desk->tracking_enabled && $this->carriers();
    }

    /** SH-01: a shipment may be created with this service. */
    public function shipmentsWith(CarrierCode $code): bool
    {
        return $this->shipments() && $this->carrier($code)
            && $this->manager->driver($code)->capabilities()->shipments && $this->manager->config($code)->createShipments;
    }

    /** TK-01. */
    public function tracking(): bool
    {
        return $this->settings->tracking_enabled && $this->desk->tracking_enabled && $this->carriers();
    }

    /**
     * TK-01, DL-01: statuses are asked from this service. A switched-off service keeps following the parcels already on
     * the way.
     */
    public function trackingOf(CarrierCode $code): bool
    {
        return $this->tracking() && $this->manager->complete($code)
            && $this->manager->driver($code)->capabilities()->tracking && $this->manager->config($code)->track;
    }

    /** TK-08. */
    public function autoShipped(): bool
    {
        return $this->tracking() && $this->settings->auto_shipped;
    }

    /** TK-09. */
    public function autoCompleted(): bool
    {
        return $this->tracking() && $this->settings->auto_completed;
    }

    /** AH-01: independent of the other parts; needs the key, its successful check and the policy (NF-132). */
    public function hints(): bool
    {
        return $this->settings->address_hints_enabled && $this->settings->policy_updated && filled($this->settings->hints_key)
            && ($this->settings->hints_check['result'] ?? null) === CarrierCheckResult::Ok->value;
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
