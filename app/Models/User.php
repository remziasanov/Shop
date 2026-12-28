<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Users\PermissionService;
use App\Services\Users\StaffTwoFactor;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * Staff account. Rights come from the role and are checked only through
 * {@see PermissionService}; `role_id` is not mass assignable.
 *
 * @property int|null $role_id
 * @property bool $is_active
 * @property bool $telegram_personal_notify TS-08: personal Telegram notifications of the staff member
 * @property Role|null $role
 * @property Carbon|null $two_factor_confirmed_at TF-02: set by {@see StaffTwoFactor} only
 * @property Carbon|null $two_factor_grace_started_at
 * @property bool $two_factor_was_protected
 * @property Carbon|null $sessions_ended_at LJ-13
 * @property Carbon|null $remember_token_issued_at TF-11
 */
#[Fillable(['name', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role_id' => 'integer',
            'is_active' => 'boolean',
            'telegram_personal_notify' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_grace_started_at' => 'datetime',
            'two_factor_was_protected' => 'boolean',
            'sessions_ended_at' => 'datetime',
            'remember_token_issued_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // TF-11: every new «remember me» token, whoever writes it (the guard, a reset, «end all sessions»).
        static::saving(function (User $user): void {
            if ($user->isDirty('remember_token')) {
                $user->remember_token_issued_at = now();
            }
        });
    }

    /**
     * TF-11: is the «remember me» token older than the days allowed? A token of unknown age is.
     */
    public function rememberTokenExpired(int $days): bool
    {
        $issued = $this->remember_token_issued_at;

        return $issued === null || $issued->copy()->addDays($days)->lessThanOrEqualTo(now());
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return HasOne<TelegramAccount, $this>
     */
    public function telegramAccount(): HasOne
    {
        return $this->hasOne(TelegramAccount::class);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active;
    }

    // The two-factor values are encrypted and written by StaffTwoFactor (TF-02); an unreadable value reads as null.

    public function getAppAuthenticationSecret(): ?string
    {
        return app(StaffTwoFactor::class)->secretOf($this);
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        app(StaffTwoFactor::class)->storeSecret($this, $secret);
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /**
     * @return list<string>|null
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return app(StaffTwoFactor::class)->recoveryCodesOf($this);
    }

    /**
     * @param  list<string>|null  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        app(StaffTwoFactor::class)->storeRecoveryCodes($this, $codes);
    }
}
