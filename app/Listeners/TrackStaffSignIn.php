<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\StaffSignInMethod;
use App\Models\User;
use App\Services\Telegram\MiniApp\StaffSessionService;
use App\Services\Users\StaffSecurityContext;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffSignInJournal;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;

/**
 * The staff guards at sign-in: the session mark of «Завершить все сеансы» (LJ-13), the trace of a «remember me»
 * restore (TF-11) and the journal (LJ-03).
 */
final class TrackStaffSignIn
{
    /** The session was restored from the «remember me» cookie, not signed in with a password. */
    public const VIA_REMEMBER = 'staff_via_remember';

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly StaffSignInJournal $journal,
    ) {}

    public function signedIn(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || ! request()->hasSession()) {
            return;
        }

        $session = request()->session();

        if ($event->guard === StaffSessionService::GUARD) {
            $this->sessions->remember($session, $user, StaffSessions::MARK_TELEGRAM);

            return;
        }

        if ($event->guard !== 'web') {
            return;
        }

        $viaRemember = Auth::guard('web')->viaRemember();

        $this->sessions->remember($session, $user);
        $viaRemember ? $session->put(self::VIA_REMEMBER, true) : $session->forget(self::VIA_REMEMBER);

        $context = app(StaffSecurityContext::class);
        $this->journal->success($user, $viaRemember ? StaffSignInMethod::Remember : ($context->method ?? StaffSignInMethod::PasswordOnly));
    }

    public function failed(Failed $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        $context = app(StaffSecurityContext::class);
        $context->credentialsFailed = true;
        $context->failedUser = $event->user instanceof User ? $event->user : null;
    }
}
