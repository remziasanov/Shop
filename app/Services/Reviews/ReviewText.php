<?php

declare(strict_types=1);

namespace App\Services\Reviews;

/**
 * RV-06, RV-14: plain text as it is stored — trimmed, without control characters, three or more empty lines made one.
 * It is never HTML: the views print it escaped.
 */
final class ReviewText
{
    public const MAX_LENGTH = 2000;

    public static function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace('/[^\P{C}\n\t\x{200D}]+/u', '', $text);
        $text = (string) preg_replace('/\n(?:[ \t]*\n){3,}/u', "\n\n", $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }
}
