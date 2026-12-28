<?php

declare(strict_types=1);

namespace App\Enums;

use App\Settings\LegalSettings;

/**
 * CK-02: the cookie categories. «Necessary» cannot be refused.
 */
enum CookieCategory: string
{
    case Necessary = 'necessary';
    case Analytics = 'analytics';
    case Marketing = 'marketing';

    public function label(): string
    {
        return __('cookies.categories.'.$this->value);
    }

    /**
     * CK-02: the description is a setting, so the shop can word it with its lawyer.
     */
    public function description(LegalSettings $legal): string
    {
        return match ($this) {
            self::Necessary => $legal->cookie_necessary_text,
            self::Analytics => $legal->cookie_analytics_text,
            self::Marketing => $legal->cookie_marketing_text,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
