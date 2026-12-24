<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-27: who may be reminded to rate a purchase.
 */
enum ReviewRequestConsent: string
{
    case OptIn = 'opt_in';
    case OptOut = 'opt_out';

    public function label(): string
    {
        return __('reviews.request_consent.'.$this->value);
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
