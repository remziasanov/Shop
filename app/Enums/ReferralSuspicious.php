<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LP-41: what happens to a suspicious invitation.
 */
enum ReferralSuspicious: string
{
    case Review = 'review';
    case Reject = 'reject';
    case Ignore = 'ignore';

    public function label(): string
    {
        return __('loyalty.referral_suspicious.'.$this->value);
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
