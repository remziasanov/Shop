<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Enums\TriggerChain;
use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;

/**
 * TC-01: the moment each chain was switched on; written by services only.
 */
final class ChainState
{
    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly ReengagementState $state,
    ) {}

    /** Records the chains that just became active and forgets the ones switched off. */
    public function sync(): void
    {
        $stored = app(ReengagementSettings::class)->chain_enabled_at;
        $next = [];

        foreach (TriggerChain::cases() as $chain) {
            if ($this->features->isEnabled(MarketingMessageKind::from('chain_'.$chain->value))) {
                $next[$chain->value] = $stored[$chain->value] ?? now()->toIso8601String();
            }
        }

        if ($next !== $stored) {
            $this->state->write(['chain_enabled_at' => $next]);
        }
    }

    /** A chain switched on past the form starts now. */
    public function enabledAt(TriggerChain $chain): CarbonImmutable
    {
        $stored = app(ReengagementSettings::class)->chain_enabled_at[$chain->value] ?? null;

        if ($stored === null) {
            $stored = now()->toIso8601String();
            $this->state->write(['chain_enabled_at' => [$chain->value => $stored] + app(ReengagementSettings::class)->chain_enabled_at]);
        }

        return CarbonImmutable::parse($stored)->setTimezone((string) config('app.timezone'));
    }
}
