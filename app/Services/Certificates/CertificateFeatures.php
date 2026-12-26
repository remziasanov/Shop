<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Settings\LoyaltySettings;

/**
 * GC-01: what the switch and the «a certificate was ever issued» mark allow. Settings only, no queries of its own.
 */
final class CertificateFeatures
{
    public const MIN_AMOUNT_RUBLES = 100;

    public const MAX_AMOUNT_LIMIT_RUBLES = 300000;

    public function __construct(
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyState $state,
    ) {}

    /**
     * Stage 34 part 1a: the admin switch stays locked until certificates can be used in orders (part 1b).
     */
    public static function switchAvailable(): bool
    {
        return false;
    }

    public function enabled(): bool
    {
        return $this->settings->certificates_enabled;
    }

    /**
     * Whether any certificate was ever issued: certificates are never deleted, so this stands for «there is at least one».
     */
    public function used(): bool
    {
        return $this->settings->certificates_used_at !== null;
    }

    /**
     * GC-28: the admin section exists while the switch is on or there is something to manage.
     */
    public function sectionVisible(): bool
    {
        return $this->enabled() || $this->used();
    }

    /** GC-17: the public balance page. */
    public function balancePage(): bool
    {
        return $this->enabled() && $this->settings->certificate_balance_page;
    }

    public function maxAmountRubles(): int
    {
        return max(self::MIN_AMOUNT_RUBLES, min($this->settings->certificate_max_amount, self::MAX_AMOUNT_LIMIT_RUBLES));
    }

    public function markUsed(): void
    {
        if ($this->settings->certificates_used_at === null) {
            $this->state->write(['certificates_used_at' => now()->toIso8601String()]);
        }
    }
}
