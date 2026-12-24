<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\PromoFailure;
use App\Models\PromoCode;
use App\Services\Promo\PromoLine;
use App\Services\Promo\PromoResult;
use App\Services\Promo\PromoService;
use App\Services\Promo\PromoViewer;

/**
 * DS-12: with a percent / fixed code two variants are calculated (all automatic discounts without the code; only the
 * combinable ones and the code on the remainders) and the cheaper total wins, a tie goes to the variant without the
 * code. A free delivery code combines with everything. Counts nothing: the code is claimed by the caller, and only when
 * it won.
 */
final class PromoCombiner
{
    public function __construct(
        private readonly PromoService $promos,
        private readonly DiscountEngine $engine,
    ) {}

    /**
     * @param  list<PromoLine>  $lines  without automatic discounts
     * @param  list<DiscountLine>  $discountLines  the same rows, same keys
     * @param  list<DiscountRuleData>  $rules
     */
    public function choose(array $lines, array $discountLines, array $rules, DiscountContext $context, PromoCode|string|null $code, PromoViewer $viewer): PricingOutcome
    {
        $all = $rules === [] ? new DiscountResult : $this->engine->evaluate($discountLines, $rules, $context);
        $withAll = $this->apply($lines, $all);

        if ($code === null || $code === '') {
            return new PricingOutcome($all, null, $withAll, $all);
        }

        if ($all->total() === 0) {
            return new PricingOutcome($all, $this->promos->evaluate($lines, $code, $viewer), $withAll, $all);
        }

        $combinable = $this->engine->evaluate($discountLines, array_values(array_filter($rules, fn (DiscountRuleData $rule): bool => $rule->combinesWithPromo)), $context);
        $withCombinable = $this->apply($lines, $combinable);
        $promo = $this->promos->evaluate($withCombinable, $code, $viewer);

        if ($promo->isApplied() && $promo->freeDelivery) {
            return new PricingOutcome($all, $promo, $withAll, $all);
        }

        if ($promo->isApplied()) {
            if ($combinable->total() + $promo->discount > $all->total()) {
                return new PricingOutcome($combinable, $promo, $withCombinable, $all, $combinable->lines !== $all->lines);
            }

            return new PricingOutcome($all, $this->lost($promo->code), $withAll, $all);
        }

        // The code is only useless because of the discounts (not by itself): the discounts are the better deal.
        if ($promo->failure === PromoFailure::NoDiscount) {
            $alone = $this->promos->evaluate($lines, $code, $viewer);

            if ($alone->isApplied()) {
                return new PricingOutcome($all, $this->lost($alone->code), $withAll, $all);
            }
        }

        return new PricingOutcome($all, $promo, $withAll, $all);
    }

    private function lost(?PromoCode $code): PromoResult
    {
        return PromoResult::failed($code, PromoFailure::AutoDiscountBetter, __('discounts.cart.code_not_better_reason'));
    }

    /**
     * @param  list<PromoLine>  $lines
     * @return list<PromoLine>
     */
    private function apply(array $lines, DiscountResult $result): array
    {
        return array_map(fn (PromoLine $line): PromoLine => $line->withAutoDiscount($result->lineFor($line->key)), $lines);
    }
}
