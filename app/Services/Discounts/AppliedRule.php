<?php

declare(strict_types=1);

namespace App\Services\Discounts;

/**
 * A rule that gave a discount: its total (kopecks) and the share of every row.
 */
final readonly class AppliedRule
{
    /**
     * @param  array<int|string, int>  $lines
     */
    public function __construct(
        public DiscountRuleData $rule,
        public int $amount,
        public array $lines,
    ) {}
}
