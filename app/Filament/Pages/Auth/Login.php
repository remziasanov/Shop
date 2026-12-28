<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Enums\StaffSignInMethod;
use App\Enums\StaffSignInReason;
use App\Models\User;
use App\Services\Users\LoginAttempt;
use App\Services\Users\StaffCodeLimit;
use App\Services\Users\StaffLoginLockout;
use App\Services\Users\StaffSecurityContext;
use App\Services\Users\StaffSignInJournal;
use App\Services\Users\StaffTwoFactor;
use App\Settings\SecuritySettings;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * The login page of the panel (TF-05): the second step is Filament's. Ours is what goes around it: the «remember me»
 * rule (TF-11), the lockout (LJ-10) and the journal of failures (LJ-03). With all three switched off the page and the
 * sign-in are exactly Filament's.
 */
class Login extends BaseLogin
{
    private const RECOVERY_PER_MINUTE = 5;

    public function authenticate(): ?LoginResponse
    {
        $settings = app(SecuritySettings::class);

        if (! $settings->two_factor_enabled && ! $settings->lockout_enabled && ! $settings->sign_in_journal_enabled) {
            return parent::authenticate();
        }

        $lockout = app(StaffLoginLockout::class);
        $journal = app(StaffSignInJournal::class);
        $context = app(StaffSecurityContext::class);
        $context->reset();

        $email = is_string($this->data['email'] ?? null) ? $this->data['email'] : '';
        $isChallenge = $this->isSubmittingMultiFactorChallenge();
        $recovery = filled($this->data['multiFactor']['app']['recoveryCode'] ?? null);
        $context->method = $isChallenge ? ($recovery ? StaffSignInMethod::RecoveryCode : StaffSignInMethod::Code) : StaffSignInMethod::PasswordOnly;

        $this->applyRememberDuration($settings);

        $attempt = null;

        if ($settings->lockout_enabled && $email !== '') {
            $attempt = $lockout->begin($email);

            if ($attempt->refused !== null) {
                $journal->locked($attempt->user, $attempt->email, $attempt->refused);
                $this->refuseLocked($attempt, $isChallenge);
            }
        }

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            $this->recordFailure($e, $email, $isChallenge, $recovery, $attempt, $context);

            throw $e;
        }

        if ($attempt !== null) {
            // No response: the password was right and the code is still to come (or Filament's own limit stopped it).
            $response === null ? $lockout->release($attempt) : $lockout->succeeded($attempt);
        }

        if ($response !== null && $context->method === StaffSignInMethod::RecoveryCode) {
            $this->announceRemainingCodes();
        }

        return $response;
    }

    /**
     * With the second step on and «Запоминать вход» at 0 there is no checkbox and the value of a request is ignored
     * (a hidden field is not dehydrated).
     */
    protected function getRememberFormComponent(): Component
    {
        $component = parent::getRememberFormComponent();
        $settings = app(SecuritySettings::class);

        return $settings->two_factor_enabled && $settings->remember_days === 0 ? $component->hidden() : $component;
    }

    /**
     * Filament counts the second step per person, five a minute: someone who knows the password could keep that full.
     * A recovery code is therefore counted per person and network, so the owner can still use one (TF-05).
     */
    protected function isMultiFactorChallengeRateLimited(Authenticatable $user): bool
    {
        $challenge = $this->data['multiFactor']['app'] ?? [];

        if (! ($challenge['useRecoveryCode'] ?? false) || blank($challenge['recoveryCode'] ?? null)) {
            return parent::isMultiFactorChallengeRateLimited($user);
        }

        $key = 'staff-recovery-challenge:'.$user->getAuthIdentifier().':'.ClientIpKey::of(request()->ip());

        if (AtomicRateLimiter::hit($key, 60) <= self::RECOVERY_PER_MINUTE) {
            return false;
        }

        Notification::make()->danger()->title(__('security.errors.too_many_codes'))->send();

        return true;
    }

    private function applyRememberDuration(SecuritySettings $settings): void
    {
        $guard = Filament::auth();

        if ($settings->two_factor_enabled && $settings->remember_days > 0 && $guard instanceof SessionGuard) {
            $guard->setRememberDuration($settings->remember_days * 24 * 60);
        }
    }

    private function refuseLocked(LoginAttempt $attempt, bool $isChallenge): never
    {
        $message = __('security.errors.locked', ['minutes' => $attempt->minutesLeft]);

        if ($isChallenge) {
            Notification::make()->danger()->title($message)->send();
        }

        throw ValidationException::withMessages([
            'data.email' => $message,
            'data.multiFactor.app.code' => $message,
        ]);
    }

    private function recordFailure(ValidationException $e, string $email, bool $isChallenge, bool $recovery, ?LoginAttempt $attempt, StaffSecurityContext $context): void
    {
        $codeFailed = $isChallenge
            && ($recovery || filled($this->data['multiFactor']['app']['code'] ?? null))
            && collect($e->errors())->keys()->contains(fn (string $key): bool => str_starts_with($key, 'data.multiFactor.'));

        if (! $context->credentialsFailed && ! $codeFailed) {
            // A form error (an empty or malformed field): nothing was tried.
            if ($attempt !== null) {
                app(StaffLoginLockout::class)->release($attempt);
            }

            return;
        }

        if ($codeFailed) {
            $user = $this->getUserUndertakingMultiFactorAuthentication();
            $reason = $recovery ? StaffSignInReason::RecoveryCode : StaffSignInReason::Code;
        } else {
            $user = $context->failedUser;
            $reason = match (true) {
                $user === null => StaffSignInReason::Unknown,
                ! $user->is_active => StaffSignInReason::Inactive,
                default => StaffSignInReason::PasswordMismatch,
            };
        }

        app(StaffSignInJournal::class)->failure($user instanceof User ? $user : null, $email, $reason);

        if ($codeFailed && ! $recovery && $user instanceof User && app(StaffCodeLimit::class)->reached($user)) {
            Notification::make()->danger()->title(__('security.errors.code_limit', ['minutes' => app(StaffCodeLimit::class)->minutesLeft($user)]))->send();
        }

        if ($attempt !== null) {
            app(StaffLoginLockout::class)->failed($attempt);
        }
    }

    /**
     * TF-05: after a recovery code, how many are left.
     */
    private function announceRemainingCodes(): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return;
        }

        $left = count(app(StaffTwoFactor::class)->recoveryCodesOf($user->fresh() ?? $user) ?? []);

        Notification::make()
            ->warning()
            ->persistent()
            ->title(__('security.recovery.left', ['count' => $left]))
            ->body(__('security.recovery.hint'))
            ->send();
    }
}
