<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CO-07: the state of a membership.
 */
enum CompanyMemberStatus: string
{
    case Invited = 'invited';
    case PendingApproval = 'pending_approval';
    case Active = 'active';
}
