<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Models\AutomationRun;
use App\Settings\IntegrationSettings;

/**
 * AR-07: the journal past its term (shop:cleanup). The rows that remember «once per request» (a sum was reached) stay.
 */
final class AutomationMaintenance
{
    private const CHUNK = 1000;

    public function __construct(private readonly AutomationFeatures $features) {}

    public function purge(float $deadline): int
    {
        if (! $this->features->seen()) {
            return 0;
        }

        $before = now()->subDays(app(IntegrationSettings::class)->automation_journal_days);
        $purged = 0;

        do {
            $ids = AutomationRun::query()
                ->where('created_at', '<', $before)
                ->where(fn ($query) => $query
                    ->where('event', '!=', AutomationTrigger::OrderTotalReached->value)
                    ->orWhereNull('result')
                    ->orWhere('result', AutomationRunResult::Skipped->value))
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : AutomationRun::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === self::CHUNK && microtime(true) < $deadline);

        return $purged;
    }
}
