<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Filament\Support\TwoFactorActions;
use App\Models\User;
use App\Support\ShopName;
use Filament\Auth\MultiFactor\App\AppAuthentication;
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
     * replacement) is not limited: whoever types it has just been shown it. Only a signed-in person has such a secret,
     * so a check with no account identified is refused: the limit fails closed.
     */
    public function verifyCode(#[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null, bool $shouldPreventCodeReuse = false): bool
    {
        $user = $this->accountOf($secret);

        if ($user === null) {
            return Filament::auth()->user() instanceof User && parent::verifyCode($code, $secret, $shouldPreventCodeReuse);
        }

        return app(StaffCodeLimit::class)->attempt($user, fn (): bool => parent::verifyCode($code, $secret, $shouldPreventCodeReuse));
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
