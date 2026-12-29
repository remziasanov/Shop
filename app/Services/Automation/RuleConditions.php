<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\AutomationTrigger;
use App\Enums\OrderStatus;
use App\Enums\WholesaleApplicationStatus;
use App\Models\AutomationRule;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WholesaleApplication;
use App\Services\Catalog\CategoryTree;
use App\Services\Warehouse\LowStockThreshold;
use App\Support\Money;

/**
 * AR-03: the fixed conditions of a rule, all joined by «and», checked against the current state of the subject.
 */
final class RuleConditions
{
    public const STAGE_APPROVED = 'approved';

    public const STAGE_SUBMITTED = 'submitted';

    /** Keys of the conditions of the events of a request (the status list only for a status change). */
    public const ORDER_KEYS = ['types', 'channels', 'group_ids', 'total_from', 'total_to', 'delivery_methods', 'payment_methods', 'has_company'];

    /**
     * @return list<string>
     */
    public static function keys(AutomationTrigger $trigger): array
    {
        return match ($trigger) {
            AutomationTrigger::OrderCreated, AutomationTrigger::OrderTotalReached => self::ORDER_KEYS,
            AutomationTrigger::OrderStatusChanged => [...self::ORDER_KEYS, 'statuses'],
            AutomationTrigger::LowStock => ['category_ids', 'only_zero'],
            AutomationTrigger::WholesaleCustomer => ['stage', 'group_ids'],
        };
    }

    /**
     * @return list<string> the keys of the conditions the subject does not meet (empty: it matches)
     */
    public function failed(AutomationRule $rule, Order|Product|ProductVariant|WholesaleApplication $subject): array
    {
        $conditions = $rule->conditions;

        return match (true) {
            $subject instanceof Order => $this->order($rule->trigger, $conditions, $subject),
            $subject instanceof WholesaleApplication => $this->application($conditions, $subject),
            default => $this->unit($conditions, $subject),
        };
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<string>
     */
    private function order(AutomationTrigger $trigger, array $conditions, Order $order): array
    {
        $failed = [];

        // «Новое обращение» no longer applies to one that was cancelled or expired meanwhile.
        if ($trigger === AutomationTrigger::OrderCreated && in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Expired], true)) {
            $failed[] = 'status';
        }

        $total = Money::fromRubles((string) $order->total);
        $channel = $order->getAttributeValue('channel');
        $checks = [
            'types' => fn (array $value): bool => in_array($order->type->value, $value, true),
            'statuses' => fn (array $value): bool => in_array($order->status->value, $value, true),
            'channels' => fn (array $value): bool => $channel !== null && in_array($channel->value, $value, true),
            'group_ids' => fn (array $value): bool => $order->customer_group_id !== null && in_array($order->customer_group_id, $value, true),
            'delivery_methods' => fn (array $value): bool => in_array($order->delivery_method, $value, true),
            'payment_methods' => fn (array $value): bool => in_array($order->payment_method, $value, true),
        ];

        foreach ($checks as $key => $check) {
            if (($conditions[$key] ?? []) !== [] && ! $check((array) $conditions[$key])) {
                $failed[] = $key;
            }
        }

        if (isset($conditions['total_from']) && $total < Money::fromRubles((string) $conditions['total_from'])) {
            $failed[] = 'total_from';
        }

        if (isset($conditions['total_to']) && $total > Money::fromRubles((string) $conditions['total_to'])) {
            $failed[] = 'total_to';
        }

        if (isset($conditions['has_company'])) {
            $company = $order->customer_company_id !== null || is_array($order->payer_snapshot['company'] ?? null);

            if ($company !== (bool) $conditions['has_company']) {
                $failed[] = 'has_company';
            }
        }

        return $failed;
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<string>
     */
    private function application(array $conditions, WholesaleApplication $application): array
    {
        $stage = $conditions['stage'] ?? self::STAGE_APPROVED;
        $wanted = $stage === self::STAGE_APPROVED ? WholesaleApplicationStatus::Approved : WholesaleApplicationStatus::New;
        $failed = $application->status === $wanted ? [] : ['stage'];
        $groups = (array) ($conditions['group_ids'] ?? []);

        if ($groups !== []) {
            $group = $stage === self::STAGE_APPROVED ? $application->decided_group_id : $application->customer?->customer_group_id;

            if ($group === null || ! in_array((int) $group, $groups, true)) {
                $failed[] = 'group_ids';
            }
        }

        return $failed;
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<string>
     */
    private function unit(array $conditions, Product|ProductVariant $unit): array
    {
        $failed = [];
        $thresholds = app(LowStockThreshold::class);
        $available = $unit->stock_qty === null ? null : max($unit->stock_qty - (int) $unit->reserved_qty, 0);

        // Restocked (or no longer watched) before the job ran.
        if ($available === null || ! $thresholds->enabled() || $available > max($thresholds->of($unit), 0)) {
            $failed[] = 'threshold';
        }

        if (($conditions['only_zero'] ?? false) && $available !== 0) {
            $failed[] = 'only_zero';
        }

        $categories = array_map(intval(...), (array) ($conditions['category_ids'] ?? []));

        if ($categories !== []) {
            $product = $unit instanceof ProductVariant ? $unit->stockProduct() : $unit;
            $tree = app(CategoryTree::class);
            $allowed = $categories;

            foreach ($categories as $category) {
                $allowed = [...$allowed, ...$tree->descendantIds($category)];
            }

            if (! in_array((int) $product->getAttribute('category_id'), $allowed, true)) {
                $failed[] = 'category_ids';
            }
        }

        return $failed;
    }
}
