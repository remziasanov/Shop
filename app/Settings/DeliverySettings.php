<?php

declare(strict_types=1);

namespace App\Settings;

use App\Services\Delivery\DeliveryFeatures;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Доставка» (NF-126, D-234). Every switch is off after an update. A switch whose parent is off does not
 * act, its stored value is left as it is ({@see DeliveryFeatures}). The keys of a service are one encrypted property
 * per service (NF-131): an array of the key fields its driver declares, never sent back to a page.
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

    /** NF-132: «Политика дополнена» — the privacy policy names the services that get data; needed for the map. */
    public bool $policy_updated;

    public bool $shipments_enabled;

    public bool $tracking_enabled;

    public bool $auto_shipped;

    public bool $auto_completed;

    public bool $address_hints_enabled;

    /** DL-09: hours a calculation of a service is cached, 1–24. */
    public int $quote_cache_hours;

    /** DL-07: days to assemble an order, added to the term of a service. */
    public int $handling_days;

    /** PP-08: the browser key of the map; encrypted, and visible in the browser once the map is opened. */
    public ?string $pickup_map_key;

    /** DL-15: the test service; only the local and testing environments ever create it. */
    public bool $fake_enabled;

    /** @phpstan-var array<string, mixed> DL-04 */
    public array $cdek_config;

    /** @phpstan-var array<string, mixed>|null DL-04, encrypted: key field name => value */
    public ?array $cdek_secrets;

    /** @phpstan-var array<string, string>|null DL-05: result, date and key fingerprint of the last check */
    public ?array $cdek_check;

    public bool $cdek_unverified_accepted;

    /** @phpstan-var array<string, mixed> DL-04 */
    public array $pochta_config;

    /** @phpstan-var array<string, mixed>|null DL-04, encrypted: key field name => value */
    public ?array $pochta_secrets;

    /** @phpstan-var array<string, string>|null DL-05: result, date and key fingerprint of the last check */
    public ?array $pochta_check;

    public bool $pochta_unverified_accepted;

    /** @phpstan-var array<string, mixed> DL-04 */
    public array $boxberry_config;

    /** @phpstan-var array<string, mixed>|null DL-04, encrypted: key field name => value */
    public ?array $boxberry_secrets;

    /** @phpstan-var array<string, string>|null DL-05: result, date and key fingerprint of the last check */
    public ?array $boxberry_check;

    public bool $boxberry_unverified_accepted;

    /** @phpstan-var array<string, mixed> DL-04 */
    public array $yandex_config;

    /** @phpstan-var array<string, mixed>|null DL-04, encrypted: key field name => value */
    public ?array $yandex_secrets;

    /** @phpstan-var array<string, string>|null DL-05: result, date and key fingerprint of the last check */
    public ?array $yandex_check;

    public bool $yandex_unverified_accepted;

    /** @phpstan-var array<string, mixed> DL-04 */
    public array $fake_config;

    /** @phpstan-var array<string, mixed>|null DL-04, encrypted: key field name => value */
    public ?array $fake_secrets;

    /** @phpstan-var array<string, string>|null DL-05: result, date and key fingerprint of the last check */
    public ?array $fake_check;

    public bool $fake_unverified_accepted;

    public static function group(): string
    {
        return 'delivery';
    }

    /** @return list<string> */
    public static function encrypted(): array
    {
        return ['pickup_map_key', 'cdek_secrets', 'pochta_secrets', 'boxberry_secrets', 'yandex_secrets', 'fake_secrets'];
    }
}
