<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\PhoneVerificationDriver;
use App\Services\Certificates\LoyaltyState;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Services\Telegram\MiniApp\MiniAppConfig;
use App\Settings\LoyaltySettings;
use App\Settings\PhoneVerificationSettings;

/**
 * LP-36: when «Приведи друга» works: its own switch, points on and a way to get a verified phone number (a real
 * verification provider or the Telegram Mini App, TG-09). Settings only, no queries.
 */
final class ReferralFeatures
{
    public function __construct(
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyState $state,
    ) {}

    /** Every condition holds: the function exists on the storefront and new invitations are made. */
    public function enabled(): bool
    {
        // The switch first: with it off nothing else is read.
        return $this->settings->referral_enabled && $this->missing() === [];
    }

    /**
     * What the function still needs besides its own switch.
     *
     * @return list<'points'|'phone'>
     */
    public function missing(): array
    {
        $missing = [];

        if (! $this->settings->points_enabled) {
            $missing[] = 'points';
        }

        if (! $this->phoneAvailable()) {
            $missing[] = 'phone';
        }

        return $missing;
    }

    /** Whether any invitation was ever made. */
    public function used(): bool
    {
        return $this->settings->referral_used_at !== null;
    }

    /** LP-45: the admin section exists while the function works or there is something to manage. */
    public function sectionVisible(): bool
    {
        return $this->enabled() || $this->used();
    }

    public function markUsed(): void
    {
        if ($this->settings->referral_used_at === null) {
            $this->state->write(['referral_used_at' => now()->toIso8601String()]);
        }
    }

    /** A working provider (the log driver does not count) or the Mini App that hands over a verified number. */
    private function phoneAvailable(): bool
    {
        if (app(PhoneVerificationService::class)->isEnabled()) {
            $phone = app(PhoneVerificationSettings::class);

            if ($phone->driver === PhoneVerificationDriver::SmsAero->value && trim((string) $phone->provider_login) !== '' && trim((string) $phone->provider_api_key) !== '') {
                return true;
            }
        }

        return app(MiniAppConfig::class)->enabled();
    }
}
