<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\MySecurity;
use App\Models\User;
use App\Services\Users\StaffGate;
use App\Services\Users\StaffTwoFactor;
use Filament\Facades\Filament;

/**
 * «Настройте вход по коду: осталось N дн.» above every page while the setup term runs (TF-07). Empty otherwise.
 */
final class TwoFactorGraceBanner
{
    public static function render(): string
    {
        $user = Filament::auth()->user();
        $twoFactor = app(StaffTwoFactor::class);

        if (! $user instanceof User || ! $twoFactor->featureOn() || $twoFactor->gate($user) !== StaffGate::Grace) {
            return '';
        }

        return view('filament.partials.two-factor-grace', ['days' => $twoFactor->graceDaysLeft($user), 'url' => MySecurity::getUrl()])->render();
    }
}
