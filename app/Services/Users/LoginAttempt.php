<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\StaffSignInReason;
use App\Models\User;

/**
 * One attempt counted by {@see StaffLoginLockout}: either refused (locked) or holding the counters it hit.
 */
final readonly class LoginAttempt
{
    /**
     * @param  array<string, int>  $counts  counter key => attempts including this one
     * @param  User|null  $user  the account the typed e-mail leads to
     * @param  string  $email  its stored e-mail, or the typed one when no account matches
     */
    public function __construct(
        public string $loginHash,
        public array $counts = [],
        public ?StaffSignInReason $refused = null,
        public int $minutesLeft = 0,
        public ?string $accountKey = null,
        public ?string $networkKey = null,
        public ?User $user = null,
        public string $email = '',
    ) {}
}
