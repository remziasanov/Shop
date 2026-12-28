<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * TF-16, LJ-09: the service messages a staff member gets about their own account.
 */
enum StaffSecurityNotice: string
{
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    case Replaced = 'replaced';
    case CodesRegenerated = 'codes_regenerated';
    case RecoveryCodeUsed = 'recovery_code_used';
    case Reset = 'reset';
    case NewDevice = 'new_device';
    case CodeGuessing = 'code_guessing';
}
