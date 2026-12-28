<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\User;
use App\Services\Users\StaffAppAuthentication;
use App\Settings\SecuritySettings;
use Filament\Facades\Filament;
use PragmaRX\Google2FA\Google2FA;

/**
 * @param  array<string, mixed>  $values
 */
function securitySettings(array $values): SecuritySettings
{
    $settings = app(SecuritySettings::class);
    $settings->fill($values);
    $settings->save();

    return $settings;
}

function securityAdmin(array $attributes = []): User
{
    return User::factory()->create($attributes + ['role_id' => roleId(SystemRole::Admin)]);
}

/**
 * Sets up the second step for a staff member the way the provider does.
 *
 * @return array{secret: string, codes: list<string>}
 */
function giveSecondStep(User $user): array
{
    $provider = app(StaffAppAuthentication::class)->recoverable();
    $secret = $provider->generateSecret();
    $codes = $provider->generateRecoveryCodes();
    $provider->saveSecret($user, $secret);
    $provider->saveRecoveryCodes($user, $codes);
    $user->refresh();

    return ['secret' => $secret, 'codes' => $codes];
}

function otp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/** Replaces the stored secret with a value that cannot be read, as after a change of APP_KEY. */
function breakSecret(User $user): void
{
    $user->newQuery()->whereKey($user->id)->toBase()->update(['app_authentication_secret' => 'not-decryptable']);
    $user->refresh();
}

function panelProvider(): StaffAppAuthentication
{
    /** @var StaffAppAuthentication $provider */
    $provider = Filament::getDefaultPanel()->getMultiFactorAuthenticationProviders()['app'];

    return $provider;
}
