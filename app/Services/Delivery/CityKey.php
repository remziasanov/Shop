<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/**
 * The comparable form of a city name (D-311): lower case, «ё» as «е», without «г.», «город», «пгт», hyphens and extra
 * spaces. «г. Казань», «Казань» and «город  КАЗАНЬ» are one key.
 */
final class CityKey
{
    public const MAX_LENGTH = 150;

    public static function of(string $city): string
    {
        $key = str_replace('ё', 'е', mb_strtolower($city, 'UTF-8'));
        $key = trim((string) preg_replace('/[\s\p{Pd}.,]+/u', ' ', $key));
        // The type words may stand before or after the name; a name that is only such a word stays as it is.
        $stripped = trim((string) preg_replace('/^(?:(?:г|гор|город|пгт|поселок городского типа) )+|(?: (?:г|город|пгт))+$/u', '', $key));

        return mb_substr($stripped === '' ? $key : $stripped, 0, self::MAX_LENGTH);
    }
}
