<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\StaffSignInMethod;
use App\Enums\StaffSignInReason;
use App\Models\User;
use App\Services\Telegram\MiniApp\StaffSessionService;
use App\Services\Users\StaffSecurityContext;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffSignInJournal;
use App\Services\Users\StaffTwoFactor;
use App\Settings\SecuritySettings;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Validated;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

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

        if (! $user instanceof User) {
            return;
        }

        $session = session()->driver();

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

        // A restore that EnsureStaffSecurity will end is no sign-in: no success line, no new device notice.
        if ($viaRemember && app(StaffTwoFactor::class)->rememberRefused($user)) {
            if (Cache::add('staff-remember-refused:'.$user->id, true, 60)) {
                $this->journal->failure($user, $user->email, StaffSignInReason::RememberRefused);
            }

            return;
        }

        $context = app(StaffSecurityContext::class);
        $this->journal->success($user, $viaRemember ? StaffSignInMethod::Remember : ($context->method ?? StaffSignInMethod::PasswordOnly));
    }

    /**
     * TF-11: a password sign-in replaces an expired token before the cookie is made, so the new cookie works for the
     * whole term and the older ones stop.
     */
    public function validated(Validated $event): void
    {
        $user = $event->user;
        $settings = app(SecuritySettings::class);

        if ($event->guard === 'web' && $user instanceof User && $settings->two_factor_enabled && $settings->remember_days > 0
            && $user->rememberTokenExpired($settings->remember_days)) {
            $user->forceFill(['remember_token' => Str::random(60)])->save();
        }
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
