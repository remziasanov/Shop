<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AutomationTrigger;
use App\Services\Automation\RuleRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * AR-05: one rule for one subject and event. A retry continues from the first action that has no result.
 */
class RunAutomationRule implements ShouldQueue
{
    use Queueable;

    public const ORDER = 'order';

    public const PRODUCT = 'product';

    public const VARIANT = 'variant';

    public const APPLICATION = 'wholesale';

    public int $tries = 3;

    public int $timeout = 20;

    public function __construct(
        public readonly int $ruleId,
        public readonly string $trigger,
        public readonly string $subjectType,
        public readonly int $subjectId,
        public readonly string $eventKey,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(RuleRunner $runner): void
    {
        $runner->run($this->ruleId, AutomationTrigger::from($this->trigger), $this->subjectType, $this->subjectId, $this->eventKey);
    }
}
