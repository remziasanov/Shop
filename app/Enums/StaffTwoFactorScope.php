<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * TF-06: whose second step of the sign-in is mandatory.
 */
enum StaffTwoFactorScope: string
{
    case AdminLevel = 'admin_level';
    case Everyone = 'everyone';

    public function label(): string
    {
        return __('security.scope.'.$this->value);
    }
}
