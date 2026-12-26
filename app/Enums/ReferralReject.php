<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LP-41: why an invitation was refused.
 */
enum ReferralReject: string
{
    case SelfInvite = 'self';
    case PhoneReused = 'phone_reused';
    case ExistingCustomer = 'existing_customer';
    case Blocked = 'blocked';
    case Expired = 'expired';
    case Limit = 'limit';
    case Returned = 'returned';
    case SmallOrder = 'small_order';
    case Suspicious = 'suspicious';
    case Inactive = 'inactive';
    case Manual = 'manual';

    public function label(): string
    {
        return __('loyalty.referral_reject.'.$this->value);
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
