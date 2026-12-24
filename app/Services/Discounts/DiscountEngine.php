<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Support\DiscountMath;

/**
 * DS-08…DS-11: the automatic discounts of the rows of one order. A pure function: no database, no writes; the rules
 * come in as plain values. Money is integer kopecks.
 */
final class DiscountEngine
{
    /** How many candidates of the «one more step» hint are tried (the cheapest ones first). */
    private const HINT_ATTEMPTS = 3;

    /**
     * @param  list<DiscountLine>  $lines  the rows of the «order» part
     * @param  list<DiscountRuleData>  $rules
     */
    public function evaluate(array $lines, array $rules, DiscountContext $context): DiscountResult
    {
        $lines = $this->sorted($lines);
        $rules = $this->ordered($rules);
        $subtotal = array_sum(array_map(fn (DiscountLine $line): int => $line->total(), $lines));
        $state = [];

        foreach ($lines as $i => $line) {
            $state[$i] = ['given' => 0, 'used' => false, 'shared' => true, 'by' => null];
        }

        $applied = [];
        $skipped = [];
        $clipped = [];

        foreach ($rules as $rule) {
            if (($reason = $this->gate($rule, $context)) !== null) {
                $skipped[] = new SkippedRule($rule, $reason);

                continue;
            }

            if (! $rule->hasTargets()) {
                $skipped[] = new SkippedRule($rule, 'no_targets');

                continue;
            }

            [$free, $occupiedBy, $discounted] = $this->candidates($lines, $state, $rule);

            if ($rule->minSubtotal !== null && $subtotal < $rule->minSubtotal) {
                $skipped[] = new SkippedRule($rule, 'subtotal', $rule->minSubtotal - $subtotal);

                continue;
            }

            if ($free === []) {
                $skipped[] = $occupiedBy !== null
                    ? new SkippedRule($rule, 'occupied', by: $occupiedBy)
                    : new SkippedRule($rule, $discounted ? 'discounted' : 'no_lines');

                continue;
            }

            $qty = array_sum(array_map(fn (int $i): int => $lines[$i]->qty, $free));
            $need = max((int) $rule->minQty, $rule->type === DiscountRuleType::NthItem ? (int) $rule->buyQty + 1 : 0);

            if ($qty < $need) {
                $skipped[] = new SkippedRule($rule, 'qty', $need - $qty);

                continue;
            }

            $remainders = [];

            foreach ($free as $i) {
                $remainders[$i] = $lines[$i]->total() - $state[$i]['given'];
            }

            $amounts = match ($rule->type) {
                DiscountRuleType::Percent => array_map(fn (int $base): int => DiscountMath::percentOf($base, $rule->value), $remainders),
                DiscountRuleType::Fixed => array_combine($free, DiscountMath::fixedShares(array_values($remainders), $rule->value)),
                DiscountRuleType::NthItem => $this->nthItem($lines, $remainders, $state, $rule),
            };

            // «Не больше, ₽»: the rule's limit, split in proportion to the calculated discounts.
            if ($rule->maxDiscount !== null && array_sum($amounts) > $rule->maxDiscount) {
                $amounts = array_combine(array_keys($amounts), DiscountMath::fixedShares(array_values($amounts), $rule->maxDiscount));
            }

            $perLine = [];

            foreach ($amounts as $i => $amount) {
                $amount = min($amount, $remainders[$i]);
                $allowed = $this->floorRoom($lines[$i], $state[$i]['given'], $context->floor);

                if ($amount > $allowed) {
                    $clipped[$lines[$i]->key] = ($clipped[$lines[$i]->key] ?? 0) + $amount - $allowed;
                    $amount = $allowed;
                }

                if ($amount > 0) {
                    $perLine[$lines[$i]->key] = $amount;
                    $state[$i]['given'] += $amount;
                }
            }

            if ($perLine === []) {
                $skipped[] = new SkippedRule($rule, 'zero');

                continue;
            }

            // DS-09: every row the rule counted is taken, also the ones it gave nothing (the paid units of «2+1»).
            foreach ($free as $i) {
                $state[$i]['used'] = true;
                $state[$i]['shared'] = $state[$i]['shared'] && $rule->stackable;
                $state[$i]['by'] ??= $rule->name();
            }

            $applied[] = new AppliedRule($rule, array_sum($perLine), $perLine);
        }

        $totals = [];

        foreach ($lines as $i => $line) {
            if ($state[$i]['given'] > 0) {
                $totals[$line->key] = $state[$i]['given'];
            }
        }

        return new DiscountResult($totals, $applied, $skipped, $clipped);
    }

    /**
     * DS-14: the closest rule that is one step away and would really add to the discount; null when there is none.
     *
     * @param  list<DiscountLine>  $lines
     * @param  list<DiscountRuleData>  $rules
     */
    public function hint(array $lines, array $rules, DiscountContext $context, DiscountResult $current): ?DiscountHint
    {
        if ($lines === []) {
            return null;
        }

        $subtotal = array_sum(array_map(fn (DiscountLine $line): int => $line->total(), $lines));
        $candidates = [];

        foreach ($current->skipped as $skip) {
            $rule = $skip->rule;

            if (! in_array($skip->reason, ['subtotal', 'qty'], true)) {
                continue;
            }

            $scope = array_values(array_filter($lines, fn (DiscountLine $line): bool => $this->eligible($line, $rule)));

            if ($scope === []) {
                continue;
            }

            $qty = array_sum(array_map(fn (DiscountLine $line): int => $line->qty, $scope));
            $need = max((int) $rule->minQty, $rule->type === DiscountRuleType::NthItem ? (int) $rule->buyQty + 1 : 0);

            if ($skip->reason === 'subtotal' && $qty >= $need) {
                $candidates[] = ['rule' => $rule, 'sum' => $skip->missing, 'qty' => null, 'cost' => $skip->missing, 'extra' => null];
            } elseif ($skip->reason === 'qty' && ($rule->minSubtotal === null || $subtotal >= $rule->minSubtotal)) {
                $cheapest = $scope[0];

                foreach ($scope as $line) {
                    if ($line->unitPrice < $cheapest->unitPrice) {
                        $cheapest = $line;
                    }
                }

                $candidates[] = ['rule' => $rule, 'sum' => null, 'qty' => $skip->missing, 'cost' => $skip->missing * $cheapest->unitPrice, 'extra' => $cheapest];
            }
        }

        usort($candidates, fn (array $a, array $b): int => [$a['cost'], $a['rule']->priority, $a['rule']->id] <=> [$b['cost'], $b['rule']->priority, $b['rule']->id]);

        foreach (array_slice($candidates, 0, self::HINT_ATTEMPTS) as $candidate) {
            $rule = $candidate['rule'];
            $with = $lines;

            if ($candidate['extra'] !== null) {
                $extra = $candidate['extra'];
                $with = array_map(fn (DiscountLine $line): DiscountLine => $line === $extra
                    ? new DiscountLine($line->key, $line->productId, $line->variantId, $line->categoryId, $line->brand, $line->qty + (int) $candidate['qty'], $line->unitPrice, $line->discounted, $line->manual, $line->costPrice)
                    : $line, $with);
            }

            // The hypothetical rule without its sum condition; it must add to what the buyer has now.
            $probe = array_map(fn (DiscountRuleData $other): DiscountRuleData => $other->id === $rule->id
                ? DiscountRuleData::fromArray([...$other->toArray(), 'minSubtotal' => null])
                : $other, $rules);
            $after = $this->evaluate($with, $probe, $context);
            $gives = array_filter($after->rules, fn (AppliedRule $a): bool => $a->rule->id === $rule->id);

            if ($gives !== [] && $after->total() > $current->total()) {
                return new DiscountHint($rule, $candidate['sum'], $candidate['qty']);
            }
        }

        return null;
    }

    /** DS-02, DS-06: period, group and channel; null when the rule may apply. */
    private function gate(DiscountRuleData $rule, DiscountContext $context): ?string
    {
        if ($context->ignoreGates) {
            return null;
        }

        return match (true) {
            ! $rule->isLiveAt($context->at->getTimestamp()) => 'period',
            $context->groupId === null || ! in_array($context->groupId, $rule->groupIds, true) => 'group',
            ! $rule->hasChannel($context->channel) => 'channel',
            default => null,
        };
    }

    private function eligible(DiscountLine $line, DiscountRuleData $rule): bool
    {
        return ! $line->manual
            && (! $line->discounted || $rule->appliesToDiscounted)
            && $rule->inScope($line->productId, $line->categoryId, $line->brand);
    }

    /**
     * DS-09: the rows the rule may still work on (a row counted or discounted by an earlier rule is free only when both
     * combine); the name of the rule holding the others; whether rows were left out
     * only because they are on promotion.
     *
     * @param  list<DiscountLine>  $lines
     * @param  array<int, array{given: int, used: bool, shared: bool, by: string|null}>  $state
     * @return array{0: list<int>, 1: string|null, 2: bool}
     */
    private function candidates(array $lines, array $state, DiscountRuleData $rule): array
    {
        $free = [];
        $occupiedBy = null;
        $discounted = false;

        foreach ($lines as $i => $line) {
            if (! $rule->inScope($line->productId, $line->categoryId, $line->brand) || $line->manual) {
                continue;
            }

            if ($line->discounted && ! $rule->appliesToDiscounted) {
                $discounted = true;

                continue;
            }

            if ($state[$i]['used'] && ! ($rule->stackable && $state[$i]['shared'])) {
                $occupiedBy ??= $state[$i]['by'];

                continue;
            }

            $free[] = $i;
        }

        return [$free, $occupiedBy, $discounted];
    }

    /**
     * «Every (N+1)-th»: all units of the rows in one row by price, the cheapest ones are discounted. Among equal prices
     * the rows with the later key give their units first.
     *
     * @param  list<DiscountLine>  $lines
     * @param  array<int, int>  $remainders  row index => what is left of the row
     * @param  array<int, array{given: int, used: bool, shared: bool, by: string|null}>  $state
     * @return array<int, int> row index => discount
     */
    private function nthItem(array $lines, array $remainders, array $state, DiscountRuleData $rule): array
    {
        $units = [];

        foreach ($remainders as $i => $remainder) {
            $units[] = [
                'index' => $i,
                'price' => $state[$i]['given'] > 0 ? intdiv($remainder, $lines[$i]->qty) : $lines[$i]->unitPrice,
                'qty' => $lines[$i]->qty,
            ];
        }

        usort($units, fn (array $a, array $b): int => $b['price'] <=> $a['price'] ?: $a['index'] <=> $b['index']);

        $count = intdiv(array_sum(array_column($units, 'qty')), (int) $rule->buyQty + 1);

        if ($rule->maxRepeats !== null) {
            $count = min($count, $rule->maxRepeats);
        }

        $amounts = array_fill_keys(array_keys($remainders), 0);

        for ($k = count($units) - 1; $k >= 0 && $count > 0; $k--) {
            $taken = min($count, $units[$k]['qty']);
            $amounts[$units[$k]['index']] += $taken * DiscountMath::percentOf($units[$k]['price'], $rule->value);
            $count -= $taken;
        }

        return $amounts;
    }

    /** DS-11: how much more the automatic discounts may take from the row. */
    private function floorRoom(DiscountLine $line, int $given, DiscountFloor $floor): int
    {
        $floorTotal = $floor === DiscountFloor::Cost && $line->costPrice !== null ? $line->costPrice * $line->qty : 0;

        return max(0, $line->total() - $given - $floorTotal);
    }

    /**
     * By product and variant, so that the result does not depend on the order of the rows (DS-09).
     *
     * @param  list<DiscountLine>  $lines
     * @return list<DiscountLine>
     */
    private function sorted(array $lines): array
    {
        usort($lines, fn (DiscountLine $a, DiscountLine $b): int => [$a->productId, $a->variantId ?? 0] <=> [$b->productId, $b->variantId ?? 0]);

        return $lines;
    }

    /**
     * @param  list<DiscountRuleData>  $rules
     * @return list<DiscountRuleData>
     */
    private function ordered(array $rules): array
    {
        usort($rules, fn (DiscountRuleData $a, DiscountRuleData $b): int => [$a->priority, $a->id] <=> [$b->priority, $b->id]);

        return $rules;
    }
}
