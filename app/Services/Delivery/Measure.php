<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use InvalidArgumentException;

/**
 * The one place that converts between what people type (kilograms, centimetres) and what is stored (whole grams and
 * millimetres, WD-02, D-309). Strings and integers only, no float.
 */
final class Measure
{
    public const MAX_WEIGHT_G = 1_000_000;

    public const MAX_SIDE_MM = 5_000;

    /**
     * Kilograms with up to three decimals («0,25», «1.5») to grams.
     *
     * @throws InvalidArgumentException not a number, not positive, more than 1000 kg
     */
    public static function gramsFromKg(string $value): int
    {
        return self::scaled($value, 3, self::MAX_WEIGHT_G);
    }

    /**
     * Centimetres with up to one decimal to millimetres.
     *
     * @throws InvalidArgumentException not a number, not positive, more than 5 m
     */
    public static function mmFromCm(string $value): int
    {
        return self::scaled($value, 1, self::MAX_SIDE_MM);
    }

    /** Grams as a plain decimal of kilograms for an input, «0.25». */
    public static function kgFromGrams(?int $grams): ?string
    {
        return $grams === null ? null : self::unscaled($grams, 3);
    }

    public static function cmFromMm(?int $millimetres): ?string
    {
        return $millimetres === null ? null : self::unscaled($millimetres, 1);
    }

    /** «250 г», «1,4 кг». */
    public static function formatWeight(int $grams): string
    {
        return $grams < 1000
            ? __('delivery.units.g', ['value' => $grams])
            : __('delivery.units.kg', ['value' => str_replace('.', ',', self::unscaled($grams, 3))]);
    }

    /** «30 × 15 × 15 см». */
    public static function formatDimensions(int $length, int $width, int $height): string
    {
        $cm = fn (int $mm): string => str_replace('.', ',', self::unscaled($mm, 1));

        return __('delivery.units.cm', ['value' => $cm($length).' × '.$cm($width).' × '.$cm($height)]);
    }

    private static function scaled(string $value, int $decimals, int $max): int
    {
        $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($value));

        if (preg_match('/^(\d{1,9})(?:\.(\d{1,'.$decimals.'})0*)?$/', $value, $match) !== 1) {
            throw new InvalidArgumentException('Not a measure.');
        }

        $number = (int) $match[1] * 10 ** $decimals + (int) str_pad($match[2] ?? '', $decimals, '0');

        if ($number < 1 || $number > $max) {
            throw new InvalidArgumentException('Measure out of range.');
        }

        return $number;
    }

    private static function unscaled(int $number, int $decimals): string
    {
        $unit = 10 ** $decimals;
        $fraction = rtrim(str_pad((string) ($number % $unit), $decimals, '0', STR_PAD_LEFT), '0');

        return intdiv($number, $unit).($fraction === '' ? '' : '.'.$fraction);
    }
}
