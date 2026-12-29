<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AutomationRule;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * AR-07: `automation_rules.view` reads the rules, `automation_rules.manage` changes them.
 */
class AutomationRulePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'automation_rules.view') || $this->allows($user, 'automation_rules.manage');
    }

    public function view(User $user, AutomationRule $rule): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'automation_rules.manage');
    }

    public function update(User $user, AutomationRule $rule): bool
    {
        return $this->allows($user, 'automation_rules.manage');
    }

    public function delete(User $user, AutomationRule $rule): bool
    {
        return $this->allows($user, 'automation_rules.manage');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
