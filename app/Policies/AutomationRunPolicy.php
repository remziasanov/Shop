<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AutomationRun;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * AR-07: the journal of the rules is read only.
 */
class AutomationRunPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'automation_rules.view') || $this->allows($user, 'automation_rules.manage');
    }

    public function view(User $user, AutomationRun $run): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AutomationRun $run): bool
    {
        return false;
    }

    public function delete(User $user, AutomationRun $run): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
