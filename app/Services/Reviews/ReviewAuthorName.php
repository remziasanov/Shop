<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewNameFormat;

/**
 * RV-29: the only name of an author that is ever shown, «Анна П.». Words that look like an e-mail or a phone are
 * dropped.
 */
final class ReviewAuthorName
{
    public const MAX_LENGTH = 40;

    public static function display(?string $name, ReviewNameFormat $format): string
    {
        $words = array_values(array_filter(
            preg_split('/\s+/u', trim((string) $name)) ?: [],
            fn (string $word): bool => $word !== '' && ! str_contains($word, '@') && preg_match_all('/\d/', $word) < 5,
        ));

        if ($words === []) {
            return __('reviews.anonymous');
        }

        $first = mb_substr($words[0], 0, self::MAX_LENGTH);

        if ($format === ReviewNameFormat::Initial && isset($words[1])) {
            $initial = mb_strtoupper(mb_substr($words[1], 0, 1));

            return mb_substr($first, 0, self::MAX_LENGTH - 3).' '.$initial.'.';
        }

        return $first;
    }
}
