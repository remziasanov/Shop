<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationTrigger;
use App\Enums\OrderStatus;
use App\Jobs\RunAutomationRule;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WholesaleApplication;
use App\Services\Stock\StockWatch;
use App\Services\Warehouse\LowStockThreshold;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AR-05: turns events into jobs of the rules that listen to them. Nothing happens while the rules are off, while a rule
 * itself is working (AR-06), or when no active rule listens (0 queries, NF-176). A failure never fails the change that
 * raised the event. Only the values that define the event are filtered here; the conditions are checked by the job.
 */
final class AutomationDispatcher
{
    public function __construct(
        private readonly AutomationFeatures $features,
        private readonly AutomationContext $context,
        private readonly AutomationRuleIndex $index,
    ) {}

    public function orderCreated(Order $order): void
    {
        $this->safely(function () use ($order): void {
            foreach ($this->index->of(AutomationTrigger::OrderCreated) as $rule) {
                $this->queue($rule['id'], AutomationTrigger::OrderCreated, RunAutomationRule::ORDER, $order->id, 'created');
            }

            $this->totalReached($order);
        });
    }

    /** AR-03: after an edit of the positions. */
    public function orderChanged(Order $order): void
    {
        $this->safely(fn () => $this->totalReached($order));
    }

    public function statusChanged(Order $order, OrderStatus $to): void
    {
        $this->safely(function () use ($order, $to): void {
            $rules = array_filter(
                $this->index->of(AutomationTrigger::OrderStatusChanged),
                fn (array $rule): bool => in_array($to->value, (array) ($rule['conditions']['statuses'] ?? []), true),
            );

            if ($rules === []) {
                return;
            }

            $key = OrderStatusHistory::query()->where('order_id', $order->id)->where('to_status', $to->value)->orderByDesc('id')->value('id');

            if ($key === null) {
                return;
            }

            foreach ($rules as $rule) {
                $this->queue($rule['id'], AutomationTrigger::OrderStatusChanged, RunAutomationRule::ORDER, $order->id, (string) $key);
            }
        });
    }

    /**
     * AR-05: units whose available quantity went down to the «low stock» threshold or to zero. Called by the stock
     * journal inside the transaction of the operation; the jobs are queued after the commit.
     */
    public function stockChanged(StockWatch $watch): void
    {
        $this->safely(function () use ($watch): void {
            $rules = $this->index->of(AutomationTrigger::LowStock);

            if ($rules === []) {
                return;
            }

            $thresholds = app(LowStockThreshold::class);

            if (! $thresholds->enabled()) {
                return;
            }

            $day = now()->format('Y-m-d');
            $jobs = [];

            foreach ($watch->entries as $entry) {
                $unit = $entry['unit'];

                if ($entry['stock'] === null || $unit->stock_qty === null || ($unit instanceof Product && ($unit->has_variants || $unit->isBundle()))) {
                    continue;
                }

                $before = max($entry['stock'] - $entry['reserved'], 0);
                $after = max($unit->stock_qty - (int) $unit->reserved_qty, 0);

                if ($after >= $before) {
                    continue;
                }

                $threshold = $thresholds->of($unit);

                // LS-02: 0 means «do not watch».
                if ($threshold <= 0 || ! (($before > $threshold && $after <= $threshold) || $after === 0)) {
                    continue;
                }

                $type = $unit instanceof ProductVariant ? RunAutomationRule::VARIANT : RunAutomationRule::PRODUCT;

                foreach ($rules as $rule) {
                    if (($rule['conditions']['only_zero'] ?? false) && $after > 0) {
                        continue;
                    }

                    $jobs[] = [$rule['id'], $type, (int) $unit->id];
                }
            }

            if ($jobs !== []) {
                DB::afterCommit(function () use ($jobs, $day): void {
                    $this->safely(function () use ($jobs, $day): void {
                        foreach ($jobs as [$ruleId, $type, $id]) {
                            $this->queue($ruleId, AutomationTrigger::LowStock, $type, $id, $day);
                        }
                    });
                });
            }
        });
    }

    public function wholesale(WholesaleApplication $application, string $stage): void
    {
        $this->safely(function () use ($application, $stage): void {
            foreach ($this->index->of(AutomationTrigger::WholesaleCustomer) as $rule) {
                if (($rule['conditions']['stage'] ?? RuleConditions::STAGE_APPROVED) === $stage) {
                    $this->queue($rule['id'], AutomationTrigger::WholesaleCustomer, RunAutomationRule::APPLICATION, $application->id, $application->id.':'.$stage);
                }
            }
        });
    }

    private function totalReached(Order $order): void
    {
        $rules = $this->index->of(AutomationTrigger::OrderTotalReached);

        if ($rules === []) {
            return;
        }

        $total = Money::fromRubles((string) $order->total);

        foreach ($rules as $rule) {
            if ($total >= Money::fromRubles((string) ($rule['conditions']['total_from'] ?? '0'))) {
                $this->queue($rule['id'], AutomationTrigger::OrderTotalReached, RunAutomationRule::ORDER, $order->id, 'total');
            }
        }
    }

    private function queue(int $ruleId, AutomationTrigger $trigger, string $subjectType, int $subjectId, string $key): void
    {
        RunAutomationRule::dispatch($ruleId, $trigger->value, $subjectType, $subjectId, $key);
    }

    private function safely(callable $work): void
    {
        try {
            if (! $this->features->enabled() || $this->context->active()) {
                return;
            }

            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
