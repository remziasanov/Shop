<?php

declare(strict_types=1);

namespace App\Services\Discounts;

/**
 * Outcome of {@see DiscountEngine::evaluate()}. Money is integer kopecks. The sum of `lines` equals the sum of the rule
 * amounts.
 */
final readonly class DiscountResult
{
    /**
     * @param  array<int|string, int>  $lines  row key => discount
     * @param  list<AppliedRule>  $rules  in the order of calculation (priority)
     * @param  list<SkippedRule>  $skipped
     * @param  array<int|string, int>  $clipped  row key => kopecks cut by the price floor (DS-11)
     */
    public function __construct(
        public array $lines = [],
        public array $rules = [],
        public array $skipped = [],
        public array $clipped = [],
    ) {}

    public function total(): int
    {
        return array_sum($this->lines);
    }

    public function lineFor(int|string $key): int
    {
        return $this->lines[$key] ?? 0;
    }

    /**
     * The discounts of one row by rule, in calculation order.
     *
     * @return list<array{name: string, amount: int}>
     */
    public function breakdownFor(int|string $key): array
    {
        $parts = [];

        foreach ($this->rules as $rule) {
            if (($rule->lines[$key] ?? 0) > 0) {
                $parts[] = ['name' => $rule->rule->name(), 'amount' => $rule->lines[$key]];
            }
        }

        return $parts;
    }
}
