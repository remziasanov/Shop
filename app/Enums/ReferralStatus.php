<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LP-39: state of an invitation.
 */
enum ReferralStatus: string
{
    case Registered = 'registered';
    case Review = 'review';
    case Qualified = 'qualified';
    case Rewarded = 'rewarded';
    case Rejected = 'rejected';

    public function label(): string
    {
        return __('loyalty.referral_status.'.$this->value);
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
