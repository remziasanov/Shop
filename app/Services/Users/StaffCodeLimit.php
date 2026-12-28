<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\StaffSecurityNotice;
use App\Enums\StaffSignInReason;
use App\Models\User;
use App\Support\AtomicRateLimiter;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The hourly limit of wrong codes of the app of one account (TF-05), whatever the lockout switch says: with the password
 * known, the six digits must not be guessable. An attempt is counted before the check, so parallel requests cannot pass
 * together; a right code gives its count back. Recovery codes are not limited here: twenty random characters cannot be
 * guessed, and the owner must be able to get in while someone else burns the attempts.
 */
final class StaffCodeLimit
{
    public const PER_HOUR = 20;

    /** Wrong codes within an hour after which the staff member is told. */
    public const NOTICE_AFTER = 5;

    private const HOUR = 3600;

    public function __construct(private readonly StaffSecurityNotifier $notifier) {}

    public function reached(User $user): bool
    {
        return RateLimiter::attempts($this->key($user)) >= self::PER_HOUR;
    }

    /**
     * A reset or «Снять блокировку» (TF-14, LJ-10).
     */
    public function clear(User $user): void
    {
        RateLimiter::clear($this->key($user));
        Cache::forget('staff-code-notice:'.$user->id);
    }

    public function minutesLeft(User $user): int
    {
        return (int) ceil(max(1, RateLimiter::availableIn($this->key($user))) / 60);
    }

    /**
     * @param  Closure(): bool  $check
     */
    public function attempt(User $user, Closure $check): bool
    {
        $count = AtomicRateLimiter::hit($this->key($user), self::HOUR);

        if ($count > self::PER_HOUR) {
            return false;
        }

        if ($check()) {
            AtomicRateLimiter::decrement($this->key($user), self::HOUR);

            return true;
        }

        // Once an hour: a notice to the person and a line of the journal.
        if ($count >= self::NOTICE_AFTER && Cache::add('staff-code-notice:'.$user->id, true, self::HOUR)) {
            app(StaffSignInJournal::class)->failure($user, $user->email, StaffSignInReason::ManyCodes);
            $this->notifier->notify($user, StaffSecurityNotice::CodeGuessing);
        }

        return false;
    }

    private function key(User $user): string
    {
        return 'staff-code-fail:'.$user->id;
    }
}
