<?php

declare(strict_types=1);

namespace App\Services\Users;

/**
 * TF-08: what a signed-in staff member may open.
 */
enum StaffGate
{
    case Open;

    /** The second step is mandatory and not set up, the term is running. */
    case Grace;

    /** Only the «Безопасность входа» page. */
    case SetupOnly;
}
