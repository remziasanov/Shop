<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationDisableReason;
use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Jobs\RunAutomationRule;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WholesaleApplication;
use App\Settings\IntegrationSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AR-05, AR-06: one run of a rule. The unique journal row makes the run happen once per subject and event key; every
 * action is executed and recorded in one transaction holding that row (the queue and the webhook outbox are tables of
 * the same database), so a retry continues from the first unfinished action and nothing is done twice.
 */
final class RuleRunner
{
    /** AR-06: failed runs in a row that switch a rule off. */
    public const FAILURES_TO_DISABLE = 20;

    public const PAUSE_SECONDS = 3600;

    private const ATTEMPTS = 3;

    public function __construct(
        private readonly AutomationFeatures $features,
        private readonly AutomationContext $context,
        private readonly RuleConditions $conditions,
        private readonly RuleActions $actions,
        private readonly AutomationNotices $notices,
    ) {}

    public function run(int $ruleId, AutomationTrigger $trigger, string $subjectType, int $subjectId, string $eventKey): void
    {
        if (! $this->features->enabled()) {
            return;
        }

        $rule = AutomationRule::query()->find($ruleId);

        if ($rule === null || ! $rule->is_active || $rule->trigger !== $trigger || $rule->paused_until?->gt(now())) {
            return;
        }

        $run = $this->claim($rule, $subjectType, $subjectId, $eventKey);

        if ($run === null) {
            return;
        }

        $this->context->during(fn () => $this->execute($rule, $run));
    }

    private function claim(AutomationRule $rule, string $subjectType, int $subjectId, string $eventKey): ?AutomationRun
    {
        $key = ['automation_rule_id' => $rule->id, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'event_key' => $eventKey];

        try {
            return AutomationRun::query()->create($key + ['event' => $rule->trigger, 'results' => [], 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            $run = AutomationRun::query()->where($key)->first();
        }

        if ($run === null || $run->result === null) {
            return $run;
        }

        // A run that did nothing does not use up «once per request» or «once a day»: a later event may still match.
        if ($run->result !== AutomationRunResult::Skipped || ! in_array($rule->trigger, [AutomationTrigger::OrderTotalReached, AutomationTrigger::LowStock], true)) {
            return null;
        }

        $reclaimed = AutomationRun::query()->whereKey($run->id)->where('result', AutomationRunResult::Skipped->value)
            ->update(['result' => null, 'results' => json_encode([]), 'created_at' => now()]);

        return $reclaimed === 1 ? $run->refresh() : null;
    }

    private function execute(AutomationRule $rule, AutomationRun $run): void
    {
        $subject = $this->subject($run);

        if ($subject === null) {
            $this->skip($run, 'gone');

            return;
        }

        // Nothing done yet: the conditions of now, and the hourly limit.
        if (($run->results ?? []) === []) {
            $failed = $this->conditions->failed($rule, $subject);

            if ($failed !== []) {
                $this->skip($run, 'conditions', $failed);

                return;
            }

            if ($this->overCap($rule)) {
                $this->skip($run, 'paused');

                return;
            }
        }

        foreach ($rule->actions as $position => $action) {
            $this->perform($rule, $run, $position, $action, $subject);
        }

        $this->finish($rule, $run);
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function perform(AutomationRule $rule, AutomationRun $run, int $position, array $action, Order|Product|ProductVariant|WholesaleApplication $subject): void
    {
        try {
            DB::transaction(function () use ($rule, $run, $position, $action, $subject): void {
                $locked = AutomationRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                $results = $locked->results ?? [];

                if (! isset($results[$position])) {
                    $results[$position] = $this->actions->execute($rule, $locked, $action, $subject);
                    $locked->update(['results' => $results]);
                }
            }, self::ATTEMPTS);
        } catch (Throwable $e) {
            report($e);

            DB::transaction(function () use ($run, $position, $action): void {
                $locked = AutomationRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                $results = $locked->results ?? [];

                if (! isset($results[$position])) {
                    $results[$position] = RuleActions::outcome((string) ($action['type'] ?? ''), RuleActions::FAILED, 'error');
                    $locked->update(['results' => $results]);
                }
            }, self::ATTEMPTS);
        }
    }

    private function finish(AutomationRule $rule, AutomationRun $run): void
    {
        $results = array_filter($run->refresh()->results ?? [], 'is_array');
        $failed = count(array_filter($results, fn (array $row): bool => $row['status'] === RuleActions::FAILED));
        $problems = count(array_filter($results, fn (array $row): bool => $row['status'] !== RuleActions::DONE && in_array($row['code'], RuleActions::PROBLEMS, true)));

        $result = match (true) {
            $failed > 0 && $failed === count($results) => AutomationRunResult::Failed,
            $failed + $problems > 0 => AutomationRunResult::Partial,
            default => AutomationRunResult::Done,
        };

        // Only the one who closes the run moves the counters of the rule.
        if (AutomationRun::query()->whereKey($run->id)->whereNull('result')->update(['result' => $result->value]) !== 1) {
            return;
        }

        DB::transaction(function () use ($rule, $failed): void {
            $locked = AutomationRule::query()->whereKey($rule->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $locked->forceFill([
                'fired_count' => $locked->fired_count + 1,
                'last_fired_at' => now(),
                'failures_in_row' => $failed > 0 ? $locked->failures_in_row + 1 : 0,
            ]);

            if ($locked->failures_in_row >= self::FAILURES_TO_DISABLE) {
                $locked->forceFill(['is_active' => false, 'disabled_reason' => AutomationDisableReason::Failures]);
            }

            $disabled = $locked->isDirty('is_active');
            $locked->saveQuietly();

            if ($disabled) {
                AutomationRuleIndex::forget();
            }
        }, self::ATTEMPTS);
    }

    /**
     * AR-06: a rule that fired more than the limit within an hour is paused for an hour, with one notice to the owner.
     */
    private function overCap(AutomationRule $rule): bool
    {
        $cap = app(IntegrationSettings::class)->automation_hourly_cap;

        return DB::transaction(function () use ($rule, $cap): bool {
            $locked = AutomationRule::query()->whereKey($rule->id)->lockForUpdate()->first();

            if ($locked === null) {
                return true;
            }

            if ($locked->paused_until?->gt(now())) {
                return true;
            }

            $fired = AutomationRun::query()
                ->where('automation_rule_id', $rule->id)
                ->where('created_at', '>', now()->subSeconds(self::PAUSE_SECONDS))
                ->where(fn ($query) => $query->whereNull('result')->orWhere('result', '!=', AutomationRunResult::Skipped->value))
                ->count();

            if ($fired <= $cap) {
                return false;
            }

            $locked->forceFill(['paused_until' => now()->addSeconds(self::PAUSE_SECONDS)])->saveQuietly();
            AutomationRuleIndex::forget();
            $this->notices->paused($locked, $cap);

            return true;
        }, self::ATTEMPTS);
    }

    /**
     * @param  list<string>  $failed
     */
    private function skip(AutomationRun $run, string $reason, array $failed = []): void
    {
        AutomationRun::query()->whereKey($run->id)->whereNull('result')->update([
            'result' => AutomationRunResult::Skipped->value,
            'results' => json_encode(['reason' => $reason] + ($failed === [] ? [] : ['failed' => $failed])),
        ]);
    }

    private function subject(AutomationRun $run): Order|Product|ProductVariant|WholesaleApplication|null
    {
        return match ($run->subject_type) {
            RunAutomationRule::ORDER => Order::query()->find($run->subject_id),
            RunAutomationRule::PRODUCT => Product::query()->find($run->subject_id),
            RunAutomationRule::VARIANT => ProductVariant::query()->find($run->subject_id),
            RunAutomationRule::APPLICATION => WholesaleApplication::query()->find($run->subject_id),
            default => null,
        };
    }

    /**
     * AR-07 «Проверить на заказе №»: what would happen, with nothing done.
     *
     * @return array{matched: bool, failed: list<string>, actions: list<string>}
     */
    public function preview(AutomationRule $rule, Order $order): array
    {
        $failed = $this->conditions->failed($rule, $order);

        return [
            'matched' => $failed === [],
            'failed' => $failed,
            'actions' => array_map(fn (array $action): string => $this->actions->describe($action, $order), $rule->actions),
        ];
    }
}
