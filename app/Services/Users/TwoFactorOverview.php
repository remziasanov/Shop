<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Models\User;

/**
 * TF-16, TF-17: who has set up the second step, who must and has not, whose secret cannot be read.
 */
final class TwoFactorOverview
{
    public function __construct(private readonly StaffTwoFactor $twoFactor) {}

    /**
     * @return array{configured: int, required_missing: list<array{name: string, days: int|null}>, unreadable: int, admins: int, admins_configured: int}
     */
    public function get(): array
    {
        $result = ['configured' => 0, 'required_missing' => [], 'unreadable' => 0, 'admins' => 0, 'admins_configured' => 0];
        $permissions = app(PermissionService::class);

        foreach (User::query()->where('is_active', true)->orderBy('name')->get() as $user) {
            $configured = $this->twoFactor->isConfigured($user);
            $isAdmin = $permissions->isAdministrator($user);

            $result['configured'] += $configured ? 1 : 0;
            $result['admins'] += $isAdmin ? 1 : 0;
            $result['admins_configured'] += $isAdmin && $configured ? 1 : 0;

            if ($configured) {
                continue;
            }

            if ($this->twoFactor->isUnreadable($user) || $user->two_factor_was_protected) {
                $result['unreadable']++;

                continue;
            }

            if ($this->twoFactor->isRequiredFor($user)) {
                $result['required_missing'][] = [
                    'name' => $user->name,
                    'days' => $user->two_factor_grace_started_at === null ? null : $this->twoFactor->graceDaysLeft($user),
                ];
            }
        }

        return $result;
    }
}
