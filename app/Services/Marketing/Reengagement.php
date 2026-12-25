<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Services\Marketing\Planners\CartReminderPlanner;
use App\Services\Marketing\Planners\ChainPlanner;

/**
 * `shop:reengage` (AC-04, TC-05, ML-10): plans the cart reminders and chain messages in the order in which kinds win
 * (ML-05) and links orders to sent messages. Sends nothing; at most 25 seconds.
 */
final class Reengagement
{
    public const BUDGET_SECONDS = 25;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly CartReminderPlanner $carts,
        private readonly ChainPlanner $chains,
        private readonly MessageAttribution $attribution,
        private readonly ReengagementState $state,
        private readonly MarketingCancellation $cancellation,
    ) {}

    /** @return array{planned: int, attributed: int} */
    public function run(): array
    {
        $result = ['planned' => 0, 'attributed' => 0];

        // NF-115: with every feature off no data is read.
        if (! $this->features->any()) {
            return $result;
        }

        $deadline = microtime(true) + self::BUDGET_SECONDS;
        // A row of a switched-off cart reminder or chain must not keep its customer from other messages.
        $this->cancellation->cancelSwitchedOff();
        $kinds = MarketingMessageKind::cases();
        usort($kinds, fn (MarketingMessageKind $a, MarketingMessageKind $b): int => $a->planOrder() <=> $b->planOrder());

        foreach ($kinds as $kind) {
            if (microtime(true) >= $deadline) {
                break;
            }

            if ($kind === MarketingMessageKind::AbandonedCart) {
                $result['planned'] += $this->carts->run($deadline);
            } elseif ($kind->chain() !== null) {
                $result['planned'] += $this->chains->run($kind->chain(), $deadline);
            }
        }

        $result['attributed'] = $this->attribution->run($deadline);
        $this->state->write(['reengage_last_run_at' => now()->toIso8601String()]);

        return $result;
    }
}
