<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieCategory;

/**
 * CK-03: a choice made on the banner with categories, stored as `2.a.m` (format version, analytics, marketing).
 */
final class CookieChoice
{
    public const VERSION = '2';

    public function __construct(public readonly bool $analytics, public readonly bool $marketing) {}

    /**
     * Null for anything that is not exactly the choice format (the simple-mode `1` included).
     */
    public static function parse(?string $value): ?self
    {
        if ($value === null || preg_match('/^'.self::VERSION.'\.([01])\.([01])$/D', $value, $parts) !== 1) {
            return null;
        }

        return new self($parts[1] === '1', $parts[2] === '1');
    }

    public function value(): string
    {
        return self::VERSION.'.'.($this->analytics ? '1' : '0').'.'.($this->marketing ? '1' : '0');
    }

    public function allows(CookieCategory $category): bool
    {
        return match ($category) {
            CookieCategory::Necessary => true,
            CookieCategory::Analytics => $this->analytics,
            CookieCategory::Marketing => $this->marketing,
        };
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $other->value() === $this->value();
    }
}
