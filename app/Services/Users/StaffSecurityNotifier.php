<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\StaffSecurityNotice;
use App\Jobs\SendStaffSecurityNotice;
use App\Models\User;
use Throwable;

/**
 * Queues the service messages of TF-16 and LJ-09. Never fails the action that caused them.
 */
final class StaffSecurityNotifier
{
    /**
     * @param  array<string, string|null>  $details  words for the message; never codes, links or secrets
     */
    public function notify(User $user, StaffSecurityNotice $notice, array $details = []): void
    {
        try {
            SendStaffSecurityNotice::dispatch((int) $user->getKey(), $notice, $details + ['at' => now()->format('d.m.Y H:i')])->afterCommit();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
