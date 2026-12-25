<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Channel of a marketing message (SB-03).
 */
enum MarketingChannel: string
{
    case Email = 'email';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __('reengagement.channels.'.$this->value);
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
