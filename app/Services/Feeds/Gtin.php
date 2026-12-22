<?php

declare(strict_types=1);

namespace App\Services\Feeds;

/**
 * EAN-8 / UPC-A / EAN-13 / ITF-14 check digit (FD-06, FD-24): only a valid barcode is published as `barcode` / `gtin`.
 */
final class Gtin
{
    public static function isValid(?string $barcode): bool
    {
        if ($barcode === null || preg_match('/^(\d{8}|\d{12,14})$/D', $barcode) !== 1) {
            return false;
        }

        $digits = array_map(intval(...), str_split($barcode));
        $check = array_pop($digits);
        $sum = 0;

        // Weights 3, 1, 3, … from the rightmost digit of the body.
        foreach (array_reverse($digits) as $i => $digit) {
            $sum += $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    public static function valid(?string $barcode): ?string
    {
        return self::isValid($barcode) ? $barcode : null;
    }
}
