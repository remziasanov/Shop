<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Enums\SignInIpMode;
use App\Enums\StaffTwoFactorScope;
use App\Exceptions\StaffAccessException;
use App\Models\User;
use App\Settings\SecuritySettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The only way the security settings are saved (TF-15, LJ-12): right, ranges and, for a change that weakens the
 * protection, a current code of the person saving. Every change goes to the admin journal with old and new values.
 */
final class SecuritySettingsWriter
{
    public const BOOLEANS = ['two_factor_enabled', 'sign_in_journal_enabled', 'new_device_notice', 'lockout_enabled', 'lockout_by_network', 'lockout_changes_need_code'];

    /** name => [min, max] */
    public const NUMBERS = [
        'two_factor_grace_days' => [0, 30],
        'remember_days' => [0, 30],
        'sign_in_retention_days' => [30, 365],
        'lockout_attempts' => [5, 50],
        'lockout_minutes' => [5, 120],
    ];

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly StaffTwoFactor $twoFactor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Names of the changes that would need a code of the person saving.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function weakening(array $data): array
    {
        $settings = app(SecuritySettings::class);
        $values = $this->normalize($data);
        $weakening = [];
        $off = fn (string $name): bool => array_key_exists($name, $values) && $settings->{$name} === true && $values[$name] === false;
        $raised = fn (string $name): bool => array_key_exists($name, $values) && $values[$name] > $settings->{$name};
        $lowered = fn (string $name): bool => array_key_exists($name, $values) && $values[$name] < $settings->{$name};

        // TF-15: the «code» tab.
        if ($off('two_factor_enabled')) {
            $weakening[] = 'two_factor_enabled';
        }

        if (($values['two_factor_required_for'] ?? null) === StaffTwoFactorScope::AdminLevel && $settings->two_factor_required_for === StaffTwoFactorScope::Everyone) {
            $weakening[] = 'two_factor_required_for';
        }

        foreach (['two_factor_grace_days', 'remember_days'] as $name) {
            if ($raised($name)) {
                $weakening[] = $name;
            }
        }

        // LJ-12: the journal and lockout tab, only while its own switch asks for a code.
        if (! $settings->lockout_changes_need_code) {
            return $weakening;
        }

        foreach (['sign_in_journal_enabled', 'lockout_enabled', 'lockout_by_network', 'new_device_notice', 'lockout_changes_need_code'] as $name) {
            if ($off($name)) {
                $weakening[] = $name;
            }
        }

        if (array_key_exists('sign_in_ip_mode', $values) && $values['sign_in_ip_mode'] !== $settings->sign_in_ip_mode) {
            $weakening[] = 'sign_in_ip_mode';
        }

        if ($lowered('sign_in_retention_days')) {
            $weakening[] = 'sign_in_retention_days';
        }

        if ($raised('lockout_attempts')) {
            $weakening[] = 'lockout_attempts';
        }

        if ($lowered('lockout_minutes')) {
            $weakening[] = 'lockout_minutes';
        }

        return $weakening;
    }

    /**
     * @param  array<string, mixed>  $data  the fields of one or both tabs
     *
     * @throws AuthorizationException
     * @throws StaffAccessException
     * @throws ValidationException
     */
    public function save(User $actor, array $data, #[SensitiveParameter] ?string $code = null): void
    {
        if (! $this->permissions->allows($actor, 'settings.security.update')) {
            throw new AuthorizationException;
        }

        $values = $this->normalize($data);
        $settings = app(SecuritySettings::class);
        $this->validate($actor, $values, $settings);

        if ($this->weakening($values) !== []) {
            if (trim((string) $code) === '') {
                // The person who has no code of their own cannot weaken the rules at all (TF-15).
                throw new StaffAccessException(__($this->twoFactor->isConfigured($actor) ? 'security.errors.code_required' : 'security.errors.setup_first'));
            }

            $this->twoFactor->assertActorCode($actor, (string) $code);
        }

        $changes = [];

        foreach ($values as $name => $value) {
            $old = $settings->{$name};

            if ($old !== $value) {
                $changes[$name] = [$this->scalar($old), $this->scalar($value)];
            }
        }

        if ($changes === []) {
            return;
        }

        $enabled2fa = ($values['two_factor_enabled'] ?? false) === true && ! $settings->two_factor_enabled;
        $shortened = array_key_exists('remember_days', $values) && $values['remember_days'] < $settings->remember_days;

        DB::transaction(function () use ($actor, $values, $settings, $changes, $enabled2fa, $shortened): void {
            foreach ($values as $name => $value) {
                $settings->{$name} = $value;
            }

            if ($settings->sign_in_journal_enabled) {
                $settings->sign_in_journal_seen = true;
            }

            $settings->save();

            // «Remember me» cookies issued under looser rules stop working (TF-11).
            if ($enabled2fa || $shortened) {
                $this->rotateRememberTokens();
            }

            $this->audit->record(AuditAction::SecuritySettingsChanged, $actor, null, ['changes' => $changes]);
        });
    }

    private function rotateRememberTokens(): void
    {
        User::query()->whereNotNull('remember_token')->eachById(function (User $user): void {
            $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
        });
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    private function validate(User $actor, array $values, SecuritySettings $settings): void
    {
        foreach (self::NUMBERS as $name => [$min, $max]) {
            if (array_key_exists($name, $values) && ($values[$name] < $min || $values[$name] > $max)) {
                throw ValidationException::withMessages(['data.'.$name => __('security.errors.range', ['min' => $min, 'max' => $max])]);
            }
        }

        $journal = $values['sign_in_journal_enabled'] ?? $settings->sign_in_journal_enabled;

        if (($values['new_device_notice'] ?? false) === true && ! $settings->new_device_notice && ! $journal) {
            throw ValidationException::withMessages(['data.new_device_notice' => __('security.errors.notice_needs_journal')]);
        }

        // LJ-12: only with the second step on and set up by the person switching it on.
        if (($values['lockout_changes_need_code'] ?? false) === true && ! $settings->lockout_changes_need_code) {
            $twoFactorOn = $values['two_factor_enabled'] ?? $settings->two_factor_enabled;

            if (! $twoFactorOn || ! $this->twoFactor->isConfigured($actor)) {
                throw ValidationException::withMessages(['data.lockout_changes_need_code' => __('security.errors.code_switch_needs_setup')]);
            }
        }
    }

    /**
     * Known fields only, in their property types.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $values = [];

        foreach (self::BOOLEANS as $name) {
            if (array_key_exists($name, $data)) {
                $values[$name] = (bool) $data[$name];
            }
        }

        foreach (array_keys(self::NUMBERS) as $name) {
            if (array_key_exists($name, $data)) {
                $values[$name] = (int) $data[$name];
            }
        }

        if (array_key_exists('two_factor_required_for', $data)) {
            $scope = $data['two_factor_required_for'];
            $values['two_factor_required_for'] = $scope instanceof StaffTwoFactorScope ? $scope : StaffTwoFactorScope::from((string) $scope);
        }

        if (array_key_exists('sign_in_ip_mode', $data)) {
            $mode = $data['sign_in_ip_mode'];
            $values['sign_in_ip_mode'] = $mode instanceof SignInIpMode ? $mode : SignInIpMode::from((string) $mode);
        }

        return $values;
    }

    private function scalar(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
