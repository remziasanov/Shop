<?php

declare(strict_types=1);

namespace App\Settings;

use App\Services\Delivery\DeliveryFeatures;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Доставка» (NF-126, D-234). Every switch is off after an update. A switch whose parent is off does not
 * act, its stored value is left as it is ({@see DeliveryFeatures}). Keys of delivery services are
 * added by the parts that use them, as encrypted properties.
 */
class DeliverySettings extends Settings
{
    /** WD-01. */
    public bool $dimensions_enabled;

    /** WD-03: weight of a unit nobody gave a weight, grams. */
    public int $default_weight_g;

    public int $default_length_mm;

    public int $default_width_mm;

    public int $default_height_mm;

    /** WD-04: weight of the packaging added to a parcel, grams. */
    public int $package_weight_g;

    /** DZ-01. */
    public bool $zones_enabled;

    /** DZ-06: shown when no delivery method is left for the address; empty = the text of lang/ru. */
    public ?string $no_delivery_text;

    public bool $carriers_enabled;

    public bool $cdek_enabled;

    public bool $pochta_enabled;

    public bool $boxberry_enabled;

    public bool $yandex_enabled;

    public bool $pickup_enabled;

    public bool $pickup_map_enabled;

    public bool $shipments_enabled;

    public bool $tracking_enabled;

    public bool $auto_shipped;

    public bool $auto_completed;

    public bool $address_hints_enabled;

    public static function group(): string
    {
        return 'delivery';
    }
}
