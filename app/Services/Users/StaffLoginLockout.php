<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Enums\StaffSignInReason;
use App\Models\User;
use App\Settings\SecuritySettings;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Lockout after failed sign-ins (LJ-10, LJ-11, D-380). Counters and locks live in the file cache. Every attempt is
 * counted before the password is checked, so parallel requests cannot pass the limit together; a success or a password
 * step that still waits for the code gives its count back.
 */
final class StaffLoginLockout
{
    public function __construct(
        private readonly StaffSignInJournal $journal,
        private readonly PermissionService $permissions,
        private readonly EscalationGuard $escalation,
        private readonly AuditLogger $audit,
        private readonly StaffCodeLimit $codeLimit,
    ) {}

    public function enabled(): bool
    {
        return app(SecuritySettings::class)->lockout_enabled;
    }

    public function begin(string $email): LoginAttempt
    {
        $settings = app(SecuritySettings::class);
        // The counter belongs to the account the login page will find, not to the spelling typed: the collation of
        // MySQL treats «ówner@» as «owner@». The same query as the user provider, run for known and unknown logins.
        $found = Auth::guard('web')->getProvider()->retrieveByCredentials(['email' => $email]);
        $user = $found instanceof User ? $found : null;
        $email = $user === null ? mb_strtolower(trim($email)) : $user->email;
        $loginHash = StaffSignInJournal::loginHash($email);
        $accountKey = $this->journal->isKnownDevice($loginHash)
            ? $this->accountKey($loginHash).':'.StaffSignInJournal::deviceHash((string) $this->journal->deviceValue())
            : $this->accountKey($loginHash);
        $networkKey = $settings->lockout_by_network ? 'staff-login:net:'.ClientIpKey::of(request()->ip()) : null;

        $keys = [$accountKey => StaffSignInReason::AccountLocked] + ($networkKey === null ? [] : [$networkKey => StaffSignInReason::NetworkLocked]);

        foreach ($keys as $key => $reason) {
            if (($left = $this->minutesLeft($key)) > 0) {
                $this->rememberNetwork($loginHash, $key, $networkKey);

                return new LoginAttempt($loginHash, refused: $reason, minutesLeft: $left, user: $user, email: $email);
            }
        }

        $counts = [];

        foreach ($keys as $key => $reason) {
            $counts[$key] = AtomicRateLimiter::hit($key, $settings->lockout_minutes * 60);

            if ($counts[$key] > $settings->lockout_attempts) {
                $this->lock($key);

                $this->rememberNetwork($loginHash, $key, $networkKey);

                return new LoginAttempt($loginHash, refused: $reason, minutesLeft: $settings->lockout_minutes, user: $user, email: $email);
            }
        }

        return new LoginAttempt($loginHash, $counts, accountKey: $accountKey, networkKey: $networkKey, user: $user, email: $email);
    }

    public function failed(LoginAttempt $attempt): void
    {
        $limit = app(SecuritySettings::class)->lockout_attempts;

        foreach ($attempt->counts as $key => $count) {
            if ($count >= $limit) {
                $this->lock($key);
                $this->rememberNetwork($attempt->loginHash, $key, $attempt->networkKey);
            }
        }
    }

    /**
     * A successful sign-in forgets the failures of the account.
     */
    public function succeeded(LoginAttempt $attempt): void
    {
        $minutes = app(SecuritySettings::class)->lockout_minutes * 60;

        if ($attempt->accountKey !== null) {
            RateLimiter::clear($attempt->accountKey);
            Cache::forget($this->lockKey($attempt->accountKey));
        }

        if ($attempt->networkKey !== null) {
            AtomicRateLimiter::decrement($attempt->networkKey, $minutes);
        }
    }

    /**
     * Gives the count back: the password was right and the code is still to come, or nothing was checked.
     */
    public function release(LoginAttempt $attempt): void
    {
        foreach (array_keys($attempt->counts) as $key) {
            AtomicRateLimiter::decrement($key, app(SecuritySettings::class)->lockout_minutes * 60);
        }
    }

    public function isLocked(User $user): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $loginHash = StaffSignInJournal::loginHash($user->email);
        $network = Cache::get('staff-login:netof:'.$loginHash);

        return $this->minutesLeft($this->accountKey($loginHash)) > 0
            || (is_string($network) && $this->minutesLeft($network) > 0);
    }

    /**
     * «Снять блокировку» (LJ-10).
     *
     * @throws AuthorizationException
     */
    public function unlock(User $actor, User $target): void
    {
        if (! $this->permissions->allows($actor, 'staff_sign_ins.manage') || ! $this->escalation->canManageUser($actor, $target)) {
            throw new AuthorizationException;
        }

        $this->forget(StaffSignInJournal::loginHash($target->email));
        $this->codeLimit->clear($target);
        $this->audit->record(AuditAction::StaffUnlocked, $actor, $target);
    }

    /**
     * For «Снять блокировку»: the locked network an account ran into.
     */
    private function rememberNetwork(string $loginHash, string $key, ?string $networkKey): void
    {
        if ($key === $networkKey) {
            Cache::put('staff-login:netof:'.$loginHash, $key, app(SecuritySettings::class)->lockout_minutes * 60);
        }
    }

    private function forget(string $loginHash): void
    {
        $network = Cache::get('staff-login:netof:'.$loginHash);

        if (is_string($network)) {
            RateLimiter::clear($network);
            Cache::forget($this->lockKey($network));
            Cache::forget('staff-login:netof:'.$loginHash);
        }

        // A new generation drops the account counter and the counters of its known devices at once.
        Cache::forever('staff-login:gen:'.$loginHash, $this->generation($loginHash) + 1);
    }

    private function accountKey(string $loginHash): string
    {
        return 'staff-login:acc:'.$loginHash.':'.$this->generation($loginHash);
    }

    private function generation(string $loginHash): int
    {
        return (int) Cache::get('staff-login:gen:'.$loginHash, 0);
    }

    private function lock(string $key): void
    {
        $seconds = app(SecuritySettings::class)->lockout_minutes * 60;

        // add(): a parallel attempt that also reached the limit does not create the lock again or prolong it.
        Cache::add($this->lockKey($key), now()->getTimestamp() + $seconds, $seconds);
    }

    private function minutesLeft(string $key): int
    {
        $until = Cache::get($this->lockKey($key));
        $left = is_numeric($until) ? (int) $until - now()->getTimestamp() : 0;

        return $left > 0 ? (int) ceil($left / 60) : 0;
    }

    private function lockKey(string $key): string
    {
        return 'staff-lock:'.$key;
    }
}
