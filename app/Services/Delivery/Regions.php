<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/** DZ-03: the built-in list of regions (config/regions.php, names in lang/ru/regions.php). */
final class Regions
{
    /** @return list<string> */
    public static function codes(): array
    {
        return array_values(array_map(strval(...), (array) config('regions')));
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && in_array($code, self::codes(), true);
    }

    public static function name(?string $code): ?string
    {
        return self::exists($code) ? __('regions.'.$code) : null;
    }

    /** @return array<string, string> code => name, by name */
    public static function options(): array
    {
        $options = [];

        foreach (self::codes() as $code) {
            $options[$code] = __('regions.'.$code);
        }

        asort($options, SORT_LOCALE_STRING);

        return $options;
    }
}
