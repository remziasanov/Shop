<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieCategory;
use App\Settings\LegalSettings;

/**
 * The values of the cookie settings as the services use them: whatever was stored, they stay inside their limits (CK-03,
 * CK-10, CK-15).
 */
final class CookieSettings
{
    public const CHOICE_DAYS_MIN = 30;

    public const CHOICE_DAYS_MAX = 395;

    public const JOURNAL_DAYS_MIN = 30;

    public const JOURNAL_DAYS_MAX = 1095;

    public const CLEANUP_NAMES_MAX = 30;

    /** `name` (analytics) or `name:marketing`. */
    public const CLEANUP_NAME_PATTERN = '/^[A-Za-z0-9_-]{1,64}(:marketing)?$/D';

    public function choiceDays(): int
    {
        return min(self::CHOICE_DAYS_MAX, max(self::CHOICE_DAYS_MIN, app(LegalSettings::class)->cookie_choice_days));
    }

    public function journalDays(): int
    {
        return min(self::JOURNAL_DAYS_MAX, max(self::JOURNAL_DAYS_MIN, app(LegalSettings::class)->cookie_journal_days));
    }

    /**
     * CK-10: the names removed when the category is refused.
     *
     * @return list<string>
     */
    public function cleanupNames(CookieCategory $category): array
    {
        $names = [];

        foreach (self::normalizeNames(app(LegalSettings::class)->cookie_cleanup_names) as $entry) {
            [$name, $mark] = array_pad(explode(':', $entry, 2), 2, null);
            $own = $mark === null ? CookieCategory::Analytics : CookieCategory::Marketing;

            if ($own === $category) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  iterable<mixed>  $names
     * @return list<string> valid unique entries, at most {@see CLEANUP_NAMES_MAX}
     */
    public static function normalizeNames(iterable $names): array
    {
        $valid = [];

        foreach ($names as $name) {
            if (is_string($name) && preg_match(self::CLEANUP_NAME_PATTERN, trim($name)) === 1) {
                $valid[trim($name)] = true;
            }
        }

        return array_slice(array_map(strval(...), array_keys($valid)), 0, self::CLEANUP_NAMES_MAX);
    }
}
