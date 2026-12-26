<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LP-02: kind of a points ledger row.
 */
enum LoyaltyOperation: string
{
    case Accrual = 'accrual';
    case Spend = 'spend';
    case Restore = 'restore';
    case Revoke = 'revoke';
    case Expire = 'expire';
    case Adjust = 'adjust';
    case ReferralReferrer = 'referral_referrer';
    case ReferralFriend = 'referral_friend';
    case Forfeit = 'forfeit';

    public function label(): string
    {
        return __('loyalty.operation.'.$this->value);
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
