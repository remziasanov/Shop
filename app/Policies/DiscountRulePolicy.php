<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DiscountRule;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * Automatic discounts (DS-01, NF-90): `discount_rules.view|create|update|delete`; managers only view by default.
 * A rule that is in orders can never be deleted, only archived (DS-18).
 */
class DiscountRulePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'discount_rules.view');
    }

    public function view(User $user, DiscountRule $rule): bool
    {
        return $this->allows($user, 'discount_rules.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'discount_rules.create');
    }

    public function update(User $user, DiscountRule $rule): bool
    {
        return $this->allows($user, 'discount_rules.update');
    }

    public function delete(User $user, DiscountRule $rule): bool
    {
        // The list loads the flag with the rows; otherwise it is asked.
        $used = array_key_exists('order_discounts_exists', $rule->getAttributes())
            ? (bool) $rule->getAttributes()['order_discounts_exists']
            : $rule->orderDiscounts()->exists();

        return $this->allows($user, 'discount_rules.delete') && ! $used;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
