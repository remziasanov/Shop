<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Enums\StaffSecurityNotice;
use App\Enums\StaffTwoFactorScope;
use App\Enums\StatusChangeSource;
use App\Exceptions\StaffAccessException;
use App\Listeners\TrackStaffSignIn;
use App\Models\User;
use App\Settings\SecuritySettings;
use App\Support\AtomicRateLimiter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The second step of the staff sign-in (TF-01…TF-16). The only writer of the two-factor columns of `users` (with the
 * Filament provider through the model methods that delegate here). The secret and the recovery codes are stored
 * encrypted; an unreadable value (the application key changed) is read as «no secret», never as an error.
 */
final class StaffTwoFactor
{
    /** Failed code checks of one staff member a minute, for the actions outside the login page. */
    private const VERIFY_PER_MINUTE = 5;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly EscalationGuard $escalation,
        private readonly AuditLogger $audit,
        private readonly StaffSecurityNotifier $notifier,
        private readonly StaffSessions $sessions,
        private readonly StaffCodeLimit $codeLimit,
    ) {}

    public function featureOn(): bool
    {
        return app(SecuritySettings::class)->two_factor_enabled;
    }

    public function secretOf(User $user): ?string
    {
        return $this->decrypt($user, 'app_authentication_secret');
    }

    /**
     * @return list<string>|null the hashes of the unused recovery codes
     */
    public function recoveryCodesOf(User $user): ?array
    {
        $json = $this->decrypt($user, 'app_authentication_recovery_codes');
        $codes = $json === null ? null : json_decode($json, true);

        return is_array($codes) ? array_values(array_map(fn (mixed $code): string => (string) $code, $codes)) : null;
    }

    public function isConfigured(User $user): bool
    {
        return $this->secretOf($user) !== null;
    }

    /**
     * A secret is stored but cannot be read (TF-12).
     */
    public function isUnreadable(User $user): bool
    {
        return $this->rawSecret($user) !== null && $this->secretOf($user) === null;
    }

    /**
     * TF-06: the Administrator role or a role with a right of a sensitive section, or one that sends data outside.
     */
    public function isAdminLevel(User $user): bool
    {
        if ($this->permissions->hasAdministratorRole($user)) {
            return true;
        }

        foreach ($this->permissions->permissionsOfRoleId($user->role_id) as $permission) {
            if (self::isAdminLevelPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public static function isAdminLevelPermission(string $permission): bool
    {
        return str_starts_with($permission, 'users.')
            || str_starts_with($permission, 'roles.')
            || str_starts_with($permission, 'system.')
            || (str_starts_with($permission, 'settings.') && str_ends_with($permission, '.update'))
            || $permission === 'staff_sign_ins.manage'
            // Stage 36 (NF-174): these two open an export of shop data to the outside.
            || $permission === 'api_tokens.manage'
            || $permission === 'webhooks.manage';
    }

    public function isRequiredFor(User $user): bool
    {
        if (! $this->featureOn()) {
            return false;
        }

        return app(SecuritySettings::class)->two_factor_required_for === StaffTwoFactorScope::Everyone || $this->isAdminLevel($user);
    }

    /**
     * TF-08: what the staff member may do now. Starts the setup term (TF-07) and records an unreadable secret (TF-12).
     */
    public function gate(User $user): StaffGate
    {
        if (! $this->featureOn() || $this->secretOf($user) !== null) {
            return StaffGate::Open;
        }

        if ($this->rawSecret($user) !== null || $user->two_factor_was_protected) {
            $this->markProtected($user);

            return StaffGate::SetupOnly;
        }

        if (! $this->isRequiredFor($user)) {
            return StaffGate::Open;
        }

        $this->startGrace($user);

        return $this->graceDaysLeft($user) > 0 ? StaffGate::Grace : StaffGate::SetupOnly;
    }

    /**
     * TF-08: the staff views of the storefront (drafts, previews) are closed like the admin while only the setup page
     * is open.
     */
    public function allowsStaffViews(User $user): bool
    {
        if (session()->get(TrackStaffSignIn::VIA_REMEMBER) === true && $this->rememberRefused($user)) {
            return false;
        }

        return $this->gate($user) !== StaffGate::SetupOnly;
    }

    /**
     * TF-11: may a session restored from the «remember me» cookie go on? Not while such cookies are off, nor with a
     * token older than the days allowed.
     */
    public function rememberRefused(User $user): bool
    {
        $settings = app(SecuritySettings::class);

        return $settings->two_factor_enabled
            && ($settings->remember_days === 0 || $user->rememberTokenExpired($settings->remember_days));
    }

    /**
     * TF-13: «Рабочее место» and the chat buttons follow the same rule as the panel.
     */
    public function allowsTelegram(User $user): bool
    {
        return $this->gate($user) !== StaffGate::SetupOnly;
    }

    /**
     * Whole days left of the setup term, 0 when it is over or was never started.
     */
    public function graceDaysLeft(User $user): int
    {
        $started = $user->two_factor_grace_started_at;

        if ($started === null) {
            return 0;
        }

        $seconds = $started->copy()->addDays(app(SecuritySettings::class)->two_factor_grace_days)->getTimestamp() - now()->getTimestamp();

        return $seconds <= 0 ? 0 : (int) ceil($seconds / 86400);
    }

    /**
     * TF-07: written once per person; two parallel requests cannot write two different times.
     */
    private function startGrace(User $user): void
    {
        if ($user->two_factor_grace_started_at !== null) {
            return;
        }

        $now = now()->startOfSecond();
        $written = DB::table('users')->where('id', $user->id)->whereNull('two_factor_grace_started_at')->update(['two_factor_grace_started_at' => $now]);
        $value = $written === 1 ? $now : DB::table('users')->where('id', $user->id)->value('two_factor_grace_started_at');

        $user->forceFill(['two_factor_grace_started_at' => $value])->syncOriginalAttribute('two_factor_grace_started_at');
    }

    private function markProtected(User $user): void
    {
        if ($user->two_factor_was_protected) {
            return;
        }

        DB::table('users')->where('id', $user->id)->update(['two_factor_was_protected' => true]);
        $user->forceFill(['two_factor_was_protected' => true])->syncOriginalAttribute('two_factor_was_protected');
    }

    /**
     * Called by the provider of Filament through the model: the setup, the replacement (a new value) and the disabling
     * (null). Side effects happen here, once per change.
     *
     * @throws AuthorizationException a mandatory second step cannot be disabled (TF-10)
     */
    public function storeSecret(User $user, #[SensitiveParameter] ?string $secret): void
    {
        $previous = $this->secretOf($user);

        if ($secret === null) {
            if ($this->rawSecret($user) === null) {
                return;
            }

            if ($this->isRequiredFor($user)) {
                throw new AuthorizationException(__('security.errors.required'));
            }

            $this->write($user, [
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'remember_token' => Str::random(60),
            ]);
            $this->audit->record(AuditAction::TwoFactorDisabled, $user, $user);
            $this->notifier->notify($user, StaffSecurityNotice::Disabled);

            return;
        }

        if ($previous === $secret) {
            return;
        }

        $this->write($user, [
            'app_authentication_secret' => Crypt::encryptString($secret),
            'app_authentication_recovery_codes' => null,
            'two_factor_confirmed_at' => now(),
            'two_factor_was_protected' => false,
            'remember_token' => Str::random(60),
        ]);
        $this->audit->record($previous === null ? AuditAction::TwoFactorEnabled : AuditAction::TwoFactorReplaced, $user, $user);
        $this->notifier->notify($user, $previous === null ? StaffSecurityNotice::Enabled : StaffSecurityNotice::Replaced);
    }

    /**
     * @param  list<string>|null  $hashes
     */
    public function storeRecoveryCodes(User $user, #[SensitiveParameter] ?array $hashes): void
    {
        $previous = $this->recoveryCodesOf($user);

        $this->write($user, [
            'app_authentication_recovery_codes' => $hashes === null ? null : Crypt::encryptString((string) json_encode($hashes)),
        ]);

        // One code less and nothing new: a recovery code was spent.
        if ($previous !== null && $hashes !== null && count($hashes) === count($previous) - 1 && array_diff($hashes, $previous) === []) {
            $this->audit->record(AuditAction::TwoFactorRecoveryUsed, $user, $user);
            $this->notifier->notify($user, StaffSecurityNotice::RecoveryCodeUsed);
        }
    }

    public function recoveryCodesRegenerated(User $user): void
    {
        $this->audit->record(AuditAction::TwoFactorRecoveryRegenerated, $user, $user);
        $this->notifier->notify($user, StaffSecurityNotice::CodesRegenerated);
    }

    /**
     * TF-14 (2): another staff member resets the second step.
     *
     * @throws AuthorizationException
     * @throws StaffAccessException
     */
    public function resetByStaff(User $actor, User $target, string $reason, #[SensitiveParameter] string $code): void
    {
        if (! $this->permissions->allows($actor, 'users.reset_two_factor')) {
            throw new AuthorizationException;
        }

        if ($actor->is($target)) {
            throw new StaffAccessException(__('security.errors.reset_self'));
        }

        if (! $this->escalation->canManageUser($actor, $target)) {
            throw new StaffAccessException(__('roles.errors.cannot_manage_user'));
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new StaffAccessException(__('security.errors.reason_required'));
        }

        // Before the code: a recovery code of the actor must not be spent on a reset that would change nothing.
        $current = $target->fresh() ?? $target;

        if ($this->rawSecret($current) === null && ! $current->two_factor_was_protected) {
            throw new StaffAccessException(__('security.errors.nothing_to_reset'));
        }

        $this->assertActorCode($actor, $code);

        DB::transaction(function () use ($actor, $target, $reason): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->wipe($locked)) {
                throw new StaffAccessException(__('security.errors.nothing_to_reset'));
            }

            $this->audit->record(AuditAction::TwoFactorReset, $actor, $locked, ['reason' => mb_substr($reason, 0, 255)]);
            $this->notifier->notify($locked, StaffSecurityNotice::Reset, ['by' => $actor->name]);
        });

        $this->codeLimit->clear($target);
    }

    /**
     * TF-14 (3): the server console, the last way back in.
     *
     * @return bool false when there was nothing to reset
     */
    public function resetFromConsole(User $target, bool $all = false): bool
    {
        // Also when there is nothing to wipe: the console is the last way back in.
        $this->codeLimit->clear($target);

        return DB::transaction(function () use ($target, $all): bool {
            /** @var User $locked */
            $locked = User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->wipe($locked)) {
                return false;
            }

            $data = ['via' => 'console'] + ($all ? ['all' => true] : []);
            $this->audit->record(AuditAction::TwoFactorReset, null, $locked, $data, StatusChangeSource::System);
            $this->notifier->notify($locked, StaffSecurityNotice::Reset, ['by' => null]);

            return true;
        });
    }

    /**
     * TF-12: a readable account gets a new setup term; an unreadable one keeps the mark and the old term.
     */
    private function wipe(User $user): bool
    {
        $readable = $this->isConfigured($user);
        $stored = $this->rawSecret($user) !== null;

        if (! $stored && ! $user->two_factor_was_protected) {
            return false;
        }

        $values = [
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_was_protected' => ! $readable,
        ];

        if ($readable) {
            $values['two_factor_grace_started_at'] = now()->startOfSecond();
        }

        $this->sessions->apply($user);
        $this->write($user, $values);

        return true;
    }

    /**
     * TF-15, TF-14: the actor proves he or she has the second factor, with a code of the app or a recovery code.
     *
     * @throws StaffAccessException
     */
    public function assertActorCode(User $actor, #[SensitiveParameter] string $code): void
    {
        $secret = $this->secretOf($actor);

        if ($secret === null) {
            throw new StaffAccessException(__('security.errors.setup_first'));
        }

        if (AtomicRateLimiter::hit('staff-2fa-verify:'.$actor->id, 60) > self::VERIFY_PER_MINUTE) {
            throw new StaffAccessException(__('security.errors.too_many_codes'));
        }

        $code = trim($code);
        app(StaffSecurityContext::class)->challengeUser = $actor;
        $provider = app(StaffAppAuthentication::class);
        $valid = preg_match('/^\d{6}$/', $code) === 1
            ? $provider->verifyCode($code, $secret, shouldPreventCodeReuse: true)
            : ($code !== '' && $provider->verifyRecoveryCode($code, $actor->fresh() ?? $actor));

        if (! $valid) {
            throw new StaffAccessException(__('security.errors.invalid_code'));
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function write(User $user, array $values): void
    {
        $user->forceFill($values)->save();
    }

    private function rawSecret(User $user): ?string
    {
        $value = $user->getAttributes()['app_authentication_secret'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function decrypt(User $user, string $column): ?string
    {
        $value = $user->getAttributes()[$column] ?? null;

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }
}
