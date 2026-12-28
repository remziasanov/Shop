<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Exceptions\StaffAccessException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * «Завершить все сеансы» (LJ-13, D-381). Sessions live in files, so they are not searched: every session remembers the
 * value of `users.sessions_ended_at` it started with and ends at its next request when the value has changed.
 */
final class StaffSessions
{
    public const MARK_WEB = 'staff_sessions_mark';

    public const MARK_TELEGRAM = 'staff_sessions_mark_tg';

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly EscalationGuard $escalation,
        private readonly AuditLogger $audit,
    ) {}

    public function remember(Session $session, User $user, string $key = self::MARK_WEB): void
    {
        $session->put($key, $this->mark($user));
    }

    public function ended(Session $session, User $user, string $key = self::MARK_WEB): bool
    {
        return (int) $session->get($key, 0) !== $this->mark($user);
    }

    /**
     * Sets the new mark and a new remember token without saving.
     */
    public function apply(User $user): void
    {
        $now = now()->startOfSecond();
        $previous = $user->sessions_ended_at;

        // A second «end all» within the same second must still change the value.
        if ($previous !== null && $now->lessThanOrEqualTo($previous)) {
            $now = $previous->copy()->addSecond();
        }

        $user->forceFill(['sessions_ended_at' => $now, 'remember_token' => Str::random(60)]);
    }

    public function end(User $user): void
    {
        $this->apply($user);
        $user->save();
    }

    /**
     * The staff member ends the other sessions of their own; the current one stays.
     */
    public function endOwn(User $user, Session $session): void
    {
        $this->end($user);
        $this->remember($session, $user);
        $this->audit->record(AuditAction::StaffSessionsEnded, $user, $user);
    }

    /**
     * @throws AuthorizationException
     * @throws StaffAccessException
     */
    public function endByStaff(User $actor, User $target, string $reason): void
    {
        if (! $this->permissions->allows($actor, 'staff_sign_ins.manage')) {
            throw new AuthorizationException;
        }

        if ($actor->is($target) || ! $this->escalation->canManageUser($actor, $target)) {
            throw new StaffAccessException(__('roles.errors.cannot_manage_user'));
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new StaffAccessException(__('security.errors.reason_required'));
        }

        $this->end($target);
        $this->audit->record(AuditAction::StaffSessionsEnded, $actor, $target, ['reason' => mb_substr($reason, 0, 255)]);
    }

    private function mark(User $user): int
    {
        return $user->sessions_ended_at?->getTimestamp() ?? 0;
    }
}
