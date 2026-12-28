<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\StaffSignInMethod;
use App\Models\User;

/**
 * What the current login request knows (scoped): the `Failed` event runs inside the timebox of the login page, so it
 * only stores here; the journal is written after the answer (LJ-03).
 */
final class StaffSecurityContext
{
    public bool $credentialsFailed = false;

    public ?User $failedUser = null;

    public ?StaffSignInMethod $method = null;

    /** The person whose code is being checked and who may not be signed in yet. */
    public ?User $challengeUser = null;

    public function reset(): void
    {
        $this->credentialsFailed = false;
        $this->failedUser = null;
        $this->method = null;
    }
}
