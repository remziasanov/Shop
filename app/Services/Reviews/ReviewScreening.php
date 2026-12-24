<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewFlag;

/**
 * RV-11: the automatic check of the text (and the name of a guest). A pure function: flags send a review to
 * moderation, they never reject it.
 */
final class ReviewScreening
{
    private const ZONES = 'ru|com|net|org|info|biz|su|io|me|online|shop|store|site|top|xyz|club|pro|by|kz|ua|рф';

    /**
     * @param  list<string>  $stopWords
     * @return list<string> ReviewFlag values, without duplicates
     */
    public static function flags(?string $text, ?string $name, array $stopWords): array
    {
        $flags = [];

        foreach ([(string) $text, (string) $name] as $value) {
            if ($value === '') {
                continue;
            }

            if (preg_match('~https?:|www\.|@|(?<![\p{L}\p{N}])[\p{L}\p{N}-]+\.(?:'.self::ZONES.')(?![\p{L}\p{N}])~iu', $value) === 1) {
                $flags[ReviewFlag::Link->value] = true;
            }

            // Seven or more digits, the usual separators between them.
            if (preg_match('/(?:\d[ \t()+.\-]*){6}\d/u', $value) === 1) {
                $flags[ReviewFlag::Phone->value] = true;
            }

            if (self::hasStopWord($value, $stopWords)) {
                $flags[ReviewFlag::StopWord->value] = true;
            }

            if (self::isShouting($value)) {
                $flags[ReviewFlag::Caps->value] = true;
            }

            if (preg_match('/([^\s\d])\1{5}/u', $value) === 1) {
                $flags[ReviewFlag::Repeats->value] = true;
            }
        }

        return array_keys($flags);
    }

    /**
     * @param  list<string>  $stopWords
     */
    private static function hasStopWord(string $value, array $stopWords): bool
    {
        $haystack = self::fold($value);

        foreach ($stopWords as $word) {
            $word = self::fold(trim($word));

            if ($word !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function fold(string $value): string
    {
        return str_replace('ё', 'е', mb_strtolower($value));
    }

    /** More than 70 % capitals among the letters of a text of 20 characters or more. */
    private static function isShouting(string $value): bool
    {
        if (mb_strlen($value) < 20) {
            return false;
        }

        $letters = preg_match_all('/\p{L}/u', $value);

        return $letters > 0 && preg_match_all('/\p{Lu}/u', $value) * 10 > $letters * 7;
    }
}
