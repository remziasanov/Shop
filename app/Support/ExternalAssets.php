<?php

declare(strict_types=1);

namespace App\Support;

use App\Settings\DeliverySettings;

/**
 * NF-131, D-314: the external scripts of the storefront that stage 32 adds, as constants of the code — never a setting.
 * The only one is the map of pickup points (JavaScript API of Yandex Maps), put on the checkout page only after the
 * buyer pressed «Показать на карте». If a `script-src` policy is ever added (D-202), its hosts come from here.
 */
final class ExternalAssets
{
    public const PICKUP_MAP = 'https://api-maps.yandex.ru/2.1/';

    public const PICKUP_MAP_HOST = 'api-maps.yandex.ru';

    /** Set when a checkout page opens its map; the points route answers only then. */
    public const MAP_SESSION_KEY = 'delivery.map_opened';

    /** The browser key of a map is public by nature; it is restricted to the site address in the account of the provider. */
    public static function pickupMapUrl(): string
    {
        return self::PICKUP_MAP.'?'.http_build_query(['apikey' => (string) app(DeliverySettings::class)->pickup_map_key, 'lang' => 'ru_RU']);
    }
}
