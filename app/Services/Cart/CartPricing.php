<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\OrderChannel;
use App\Models\Cart;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Discounts\DiscountEngine;
use App\Services\Discounts\DiscountLine;
use App\Services\Discounts\DiscountRuleData;
use App\Services\Discounts\PromoCombiner;
use App\Services\Promo\PromoCartService;
use App\Services\Promo\PromoViewer;
use App\Support\Money;

/**
 * DS-13: the one place the storefront prices a cart: automatic discounts, the promo code (the better of the two
 * variants, DS-12) and the hint. Reads nothing but the cached rules; counts nothing.
 */
final class CartPricing
{
    public function __construct(
        private readonly AutoDiscounts $auto,
        private readonly PromoCombiner $combiner,
        private readonly DiscountEngine $engine,
        private readonly PromoCartService $promos,
    ) {}

    public function for(Cart $cart, CartSummary $summary, OrderChannel $channel = OrderChannel::Web, ?PromoViewer $viewer = null): CartPricingResult
    {
        $viewer ??= $this->promos->viewer();
        $rules = $this->auto->rules();
        $lines = $this->promos->lines($summary);
        $discountLines = [];

        if ($rules !== []) {
            $costs = [];

            foreach ($summary->lines as $line) {
                $cost = $line->variant->cost_price ?? $line->product?->cost_price;
                $costs[$line->item->id] = $cost === null ? null : Money::fromRubles((string) $cost);
            }

            $discountLines = array_map(fn ($line): DiscountLine => DiscountLine::fromPromoLine($line, $costs[$line->key] ?? null), $lines);
        }

        $context = $this->auto->context($viewer->groupId, $channel);
        $outcome = $this->combiner->choose($lines, $discountLines, $rules, $context, $cart->promo_code, $viewer);
        $hint = null;

        if ($rules !== []) {
            // The hint is measured against all discounts, whether or not the code won.
            $all = $this->engine->evaluate($discountLines, $rules, $context);
            $hint = $this->engine->hint($discountLines, $rules, $context, $all)?->text();
        }

        $needsChannel = array_filter($rules, fn (DiscountRuleData $rule): bool => in_array(OrderChannel::Pwa->value, $rule->channels, true)) !== [];

        return new CartPricingResult($outcome->discounts, $outcome->promo, $outcome->partial, $hint, $needsChannel);
    }
}
