<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Services\Discounts\AppliedRule;
use App\Services\Discounts\DiscountResult;
use App\Services\Promo\PromoResult;
use App\Support\Money;

/**
 * What the cart, the checkout and the order service show and compare (DS-13): the automatic discounts, the promo code
 * and the «one more step» hint. Money is integer kopecks, row keys are cart item ids.
 */
final readonly class CartPricingResult
{
    public function __construct(
        public DiscountResult $discounts,
        public ?PromoResult $promo,
        public bool $partial,
        public ?string $hint,
        /** Some rule tells the site from the installed app: the page has to say where it runs (DS-17). */
        public bool $needsChannel = false,
        /** @var list<array{text: string, url: string}> BT-06: «add the companion» hints of «Купите вместе». */
        public array $togetherHints = [],
    ) {}

    public function autoDiscount(): int
    {
        return $this->discounts->total();
    }

    public function promoDiscount(): int
    {
        return $this->promo?->isApplied() === true ? $this->promo->discount : 0;
    }

    public function discount(): int
    {
        return $this->autoDiscount() + $this->promoDiscount();
    }

    /** Everything taken off one row. */
    public function lineDiscount(int $itemId): int
    {
        return $this->discounts->lineFor($itemId) + ($this->promo?->isApplied() === true ? $this->promo->discountFor($itemId) : 0);
    }

    /**
     * «2+1: −350 ₽» for a row, by rule.
     *
     * @return list<string>
     */
    public function lineNotes(int $itemId): array
    {
        return array_map(
            fn (array $part): string => __('discounts.cart.line', ['name' => $part['name'], 'amount' => Money::format($part['amount'])]),
            $this->discounts->breakdownFor($itemId),
        );
    }

    /**
     * The totals rows, one per rule, in priority order (DS-14).
     *
     * @return list<array{label: string, amount: int}>
     */
    public function rows(): array
    {
        return array_map(
            fn (AppliedRule $rule): array => ['label' => __('discounts.cart.rule', ['name' => $rule->rule->name()]), 'amount' => $rule->amount],
            $this->discounts->rules,
        );
    }
}
