<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Settings\ReengagementSettings;

/**
 * Which advertising features are on (NF-115, SB-01). Every switch needs the consent switch: without it nothing is
 * collected and nothing is sent, whatever the other values say.
 */
final class MarketingFeatures
{
    /** SG-01: segments need no consent switch. */
    public function segments(): bool
    {
        return $this->settings()->segments_enabled;
    }

    /** SG-04, TC-01: the customer figures are kept while segments or chains are on. */
    public function statsNeeded(): bool
    {
        $settings = $this->settings();

        return $settings->segments_enabled || ($settings->consent_enabled && $settings->chains_enabled);
    }

    public function consent(): bool
    {
        return $this->settings()->consent_enabled;
    }

    public function isEnabled(MarketingMessageKind $kind): bool
    {
        $settings = $this->settings();

        if (! $settings->consent_enabled) {
            return false;
        }

        return match ($kind) {
            MarketingMessageKind::AbandonedCart => $settings->abandoned_cart_enabled,
            MarketingMessageKind::ChainWelcome => $settings->chains_enabled && $settings->chain_welcome_enabled,
            MarketingMessageKind::ChainWinback => $settings->chains_enabled && $settings->chain_winback_enabled,
            MarketingMessageKind::ChainRepeat => $settings->chains_enabled && $settings->chain_repeat_enabled,
            MarketingMessageKind::Mailing => $settings->mailings_enabled,
        };
    }

    /**
     * @return list<MarketingMessageKind>
     */
    public function enabledKinds(): array
    {
        return array_values(array_filter(MarketingMessageKind::cases(), fn (MarketingMessageKind $kind): bool => $this->isEnabled($kind)));
    }

    public function any(): bool
    {
        return $this->enabledKinds() !== [];
    }

    private function settings(): ReengagementSettings
    {
        return app(ReengagementSettings::class);
    }
}
