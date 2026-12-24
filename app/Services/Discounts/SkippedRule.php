<?php

declare(strict_types=1);

namespace App\Services\Discounts;

/**
 * Why a rule gave nothing (DS-24). `reason` is a key of `discounts.preview.reasons`.
 */
final readonly class SkippedRule
{
    public function __construct(
        public DiscountRuleData $rule,
        public string $reason,
        /** Kopecks or units missing, when the reason is about an amount. */
        public int $missing = 0,
        /** The rule that holds the rows, for «occupied». */
        public ?string $by = null,
    ) {}
}
