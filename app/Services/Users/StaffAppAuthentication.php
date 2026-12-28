<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Filament\Support\TwoFactorActions;
use App\Models\User;
use App\Support\ShopName;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

/**
 * The «authenticator app» provider of Filament (TF-03), asked only while the switch is on (TF-01): an unreadable secret
 * counts as none (TF-12). The actions of the «Безопасность входа» page are in {@see TwoFactorActions}.
 */
final class StaffAppAuthentication extends AppAuthentication
{
    /** TF-03: one step of 30 seconds before and after the current one (Filament allows eight). */
    protected int $codeWindow = 1;

    public function isEnabled(Authenticatable $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $twoFactor = app(StaffTwoFactor::class);

        return $twoFactor->featureOn() && $twoFactor->isConfigured($user);
    }

    public function getBrandName(): string
    {
        return ShopName::get();
    }

    public function getChallengeFormComponents(Authenticatable $user): array
    {
        // The code check of the second step runs for a person who is not signed in yet.
        app(StaffSecurityContext::class)->challengeUser = $user instanceof User ? $user : null;

        return parent::getChallengeFormComponents($user);
    }

    /**
     * Every check of a code against the stored secret counts towards the hourly limit (TF-05). A pending secret (setup,
     * replacement) is not limited: whoever types it has just been shown it.
     */
    public function verifyCode(#[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null, bool $shouldPreventCodeReuse = false): bool
    {
        $user = $this->accountOf($secret);

        if ($user === null) {
            return parent::verifyCode($code, $secret, $shouldPreventCodeReuse);
        }

        return app(StaffCodeLimit::class)->attempt($user, fn (): bool => parent::verifyCode($code, $secret, $shouldPreventCodeReuse));
    }

    public function verifyRecoveryCode(#[SensitiveParameter] string $recoveryCode, ?HasAppAuthenticationRecovery $user = null): bool
    {
        $account = $user ?? Filament::auth()->user();

        if (! $account instanceof User) {
            return false;
        }

        return app(StaffCodeLimit::class)->attempt($account, fn (): bool => parent::verifyRecoveryCode($recoveryCode, $account));
    }

    private function accountOf(#[SensitiveParameter] ?string $secret): ?User
    {
        $signedIn = Filament::auth()->user();

        if ($secret === null) {
            return $signedIn instanceof User ? $signedIn : null;
        }

        foreach ([app(StaffSecurityContext::class)->challengeUser, $signedIn] as $user) {
            if ($user instanceof User && app(StaffTwoFactor::class)->secretOf($user) === $secret) {
                return $user;
            }
        }

        return null;
    }
}
