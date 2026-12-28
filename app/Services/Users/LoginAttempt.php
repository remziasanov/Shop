<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\StaffSignInReason;

/**
 * One attempt counted by {@see StaffLoginLockout}: either refused (locked) or holding the counters it hit.
 */
final readonly class LoginAttempt
{
    /**
     * @param  array<string, int>  $counts  counter key => attempts including this one
     */
    public function __construct(
        public string $loginHash,
        public array $counts = [],
        public ?StaffSignInReason $refused = null,
        public int $minutesLeft = 0,
        public ?string $accountKey = null,
        public ?string $networkKey = null,
    ) {}
}
