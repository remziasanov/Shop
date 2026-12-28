<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LJ-03: what completed a successful sign-in.
 */
enum StaffSignInMethod: string
{
    case PasswordOnly = 'password';
    case Code = 'code';
    case RecoveryCode = 'recovery_code';
    case Remember = 'remember';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __('security.method.'.$this->value);
    }
}
