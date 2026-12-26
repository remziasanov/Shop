<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Support;

use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Models\DiscountRule;
use App\Services\Discounts\DiscountRuleData;
use App\Services\Discounts\DiscountTexts;
use App\Support\Money;

/**
 * The words of the list and the card of a rule. Targets and groups must be loaded.
 */
final class DiscountRuleSummary
{
    /** DS-02: computed status. */
    public static function status(DiscountRule $rule): string
    {
        return __('discounts.admin.statuses.'.self::statusKey($rule));
    }

    public static function statusKey(DiscountRule $rule): string
    {
        return match (true) {
            $rule->archived_at !== null => 'archived',
            ! $rule->is_active => 'draft',
            $rule->starts_at !== null && $rule->starts_at->isFuture() => 'scheduled',
            $rule->ends_at !== null && $rule->ends_at->isPast() => 'finished',
            default => 'running',
        };
    }

    public static function value(DiscountRule $rule): string
    {
        return DiscountTexts::short(DiscountRuleData::fromModel($rule->loadMissing(['targets', 'groups'])));
    }

    public static function scope(DiscountRule $rule): string
    {
        if ($rule->type === DiscountRuleType::Together) {
            $companions = $rule->targets->where('role', DiscountTargetRole::Companion)->count();
            $main = $rule->targets->count() - $companions;

            return $main === 0 || $companions === 0
                ? $rule->scope->label().': '.__('discounts.admin.no_targets')
                : __('discounts.admin.together_scope', ['scope' => $rule->scope->label(), 'main' => $main, 'companions' => $companions]);
        }

        if ($rule->scope !== PromoScope::All && $rule->targets->isEmpty()) {
            return $rule->scope->label().': '.__('discounts.admin.no_targets');
        }

        return $rule->scope === PromoScope::All ? $rule->scope->label() : $rule->scope->label().' ('.$rule->targets->count().')';
    }

    public static function conditions(DiscountRule $rule): string
    {
        $parts = [];

        if ($rule->min_subtotal !== null) {
            $parts[] = __('discounts.admin.from_sum', ['sum' => Money::format(Money::fromRubles($rule->min_subtotal))]);
        }

        if ($rule->min_qty !== null) {
            $parts[] = __('discounts.admin.from_qty', ['qty' => $rule->min_qty]);
        }

        return $parts === [] ? '—' : implode(', ', $parts);
    }

    public static function groups(DiscountRule $rule): string
    {
        return $rule->groups->pluck('name')->implode(', ');
    }

    public static function channels(DiscountRule $rule): string
    {
        $channels = $rule->channels ?? [];

        return $channels === [] ? __('discounts.admin.all_channels')
            : implode(', ', array_map(fn (string $value): string => OrderChannel::tryFrom($value)?->label() ?? $value, $channels));
    }

    public static function period(DiscountRule $rule): string
    {
        if ($rule->starts_at === null && $rule->ends_at === null) {
            return '—';
        }

        return ($rule->starts_at?->format('d.m.Y H:i') ?? '…').' – '.($rule->ends_at?->format('d.m.Y H:i') ?? '…');
    }
}
