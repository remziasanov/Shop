<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Support\Money;

/**
 * DS-14: «one more step» to a discount: the sum (kopecks) or the number of units that is missing.
 */
final readonly class DiscountHint
{
    public function __construct(
        public DiscountRuleData $rule,
        public ?int $missingSum = null,
        public ?int $missingQty = null,
    ) {}

    public function text(): string
    {
        if ($this->missingSum !== null) {
            return __('discounts.cart.hint_sum', ['sum' => Money::format($this->missingSum), 'reward' => $this->reward()]);
        }

        $rule = $this->rule;
        $qty = (int) $this->missingQty;

        if ($rule->type === DiscountRuleType::NthItem) {
            return __($rule->value >= 10000 ? 'discounts.cart.hint_qty_free' : 'discounts.cart.hint_qty_nth', [
                'qty' => $qty,
                'nth' => DiscountTexts::ordinal((int) $rule->buyQty + 1),
                'percent' => DiscountTexts::percent($rule->value),
            ]);
        }

        return __('discounts.cart.hint_qty', ['qty' => $qty, 'reward' => $this->reward()]);
    }

    private function reward(): string
    {
        return DiscountTexts::reward($this->rule);
    }
}
