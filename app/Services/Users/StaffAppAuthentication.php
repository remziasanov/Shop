<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Filament\Support\TwoFactorActions;
use App\Models\User;
use App\Support\ShopName;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The «authenticator app» provider of Filament (TF-03), asked only while the switch is on (TF-01): an unreadable secret
 * counts as none (TF-12). The actions of the «Безопасность входа» page are in {@see TwoFactorActions}.
 */
final class StaffAppAuthentication extends AppAuthentication
{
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
}
