<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Services\Certificates\LoyaltyState;
use App\Settings\LoyaltySettings;

/**
 * LP-01: what the «Бонусные баллы» switch and the «points were ever written» mark allow. Settings only, no queries.
 */
final class LoyaltyFeatures
{
    public function __construct(
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyState $state,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->points_enabled;
    }

    /** Whether any points journal row was ever written. */
    public function used(): bool
    {
        return $this->settings->points_used_at !== null;
    }

    /** The admin surfaces exist while the switch is on or there is something to manage. */
    public function sectionVisible(): bool
    {
        return $this->enabled() || $this->used();
    }

    /** LP-29: the hints on the product card, in the cart and at checkout. */
    public function hints(): bool
    {
        return $this->enabled() && $this->settings->points_show_hints;
    }

    public function markUsed(): void
    {
        if ($this->settings->points_used_at === null) {
            $this->state->write(['points_used_at' => now()->toIso8601String()]);
        }
    }

    /**
     * LP-06: the multiplier of a group in hundredths; a missing group counts as 1.00.
     */
    public static function multiplier(?CustomerGroup $group): int
    {
        return $group === null || ! $group->exists ? 100 : LoyaltyCalculator::hundredths((string) ($group->loyalty_multiplier ?? '1'));
    }

    /** LP-11, LP-32: a blocked or anonymized customer neither earns nor spends. */
    public static function mayTakePart(?Customer $customer): bool
    {
        return $customer !== null && ! $customer->is_blocked && $customer->anonymized_at === null;
    }
}
