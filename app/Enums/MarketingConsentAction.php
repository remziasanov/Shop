<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Journal action (SB-05). `suspended` marks an address that refuses mail (SB-12): the consent stays.
 */
enum MarketingConsentAction: string
{
    case Granted = 'granted';
    case Revoked = 'revoked';
    case Suspended = 'suspended';

    public function label(): string
    {
        return __('consent.actions.'.$this->value);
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
