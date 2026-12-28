<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LJ-03: why an attempt failed or was refused.
 */
enum StaffSignInReason: string
{
    case PasswordMismatch = 'password';
    case Code = 'code';
    /** TF-05: several wrong codes within an hour. */
    case ManyCodes = 'many_codes';
    case RecoveryCode = 'recovery_code';
    case Inactive = 'inactive';
    case Unknown = 'unknown';
    case AccountLocked = 'account_locked';
    case NetworkLocked = 'network_locked';

    public function label(): string
    {
        return __('security.reason.'.$this->value);
    }
}
