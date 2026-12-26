<?php

declare(strict_types=1);

namespace App\Livewire\Storefront\Concerns;

use App\Enums\CheckoutChoice;
use App\Models\Cart;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartPricingResult;
use App\Services\Cart\CartService;
use App\Services\Cart\CartSummary;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyPayments;

/**
 * The «Баллы» box of the checkout (LP-11, LP-12). The wanted number is remembered in the cart
 * (`carts.points_to_spend`) and lowered to the limit at every render; the page only sends a number.
 */
trait HandlesPoints
{
    /**
     * The points the page showed as spent are kept among the locked «shown» values, under key -1 (no cart row has it):
     * only compared at submit (LP-15). A page without points has no such entry.
     */
    private const SHOWN_POINTS = -1;

    /** «Списать баллы» ticks the largest number: the render lowers it to the limit. */
    private const ALL_POINTS = 1000000000;

    public function setPoints(mixed $value): void
    {
        $cart = app(CartService::class)->current(request());

        if ($cart === null || ! app(LoyaltyFeatures::class)->enabled() || app(ViewerContext::class)->customer() === null) {
            return;
        }

        $points = $value === 'all' ? self::ALL_POINTS : max(0, min(self::ALL_POINTS, is_numeric($value) ? (int) $value : 0));
        $cart->forceFill(['points_to_spend' => $points === 0 ? null : $points])->save();
    }

    /**
     * Null (and no query) while points are off, without an order part, or for a viewer who takes no part.
     *
     * @return array{guest: bool, balance: int, max: int, points: int, reason: string|null}|null
     */
    protected function pointsState(?Cart $cart, ?CartSummary $summary, ?CartPricingResult $pricing, int $promoDiscount, bool $hasOrder): ?array
    {
        $features = app(LoyaltyFeatures::class);

        if ($cart === null || $summary === null || ! $hasOrder || ! $features->enabled()) {
            return null;
        }

        $viewer = app(ViewerContext::class);

        if ($viewer->customer() === null) {
            return $features->hints() ? ['guest' => true, 'balance' => 0, 'max' => 0, 'points' => 0, 'reason' => null] : null;
        }

        $offer = app(LoyaltyPayments::class)->offer($viewer->customer(), $viewer->group(), self::pointsRests($summary, $pricing), $promoDiscount);
        $points = $offer === null ? 0 : min((int) $cart->points_to_spend, $offer['max']);

        // The stored choice never exceeds the current limit.
        if ($cart->points_to_spend !== null && $cart->points_to_spend !== ($points === 0 ? null : $points) && ($offer === null || $offer['reason'] === null)) {
            $cart->forceFill(['points_to_spend' => $points === 0 ? null : $points])->save();
        }

        return $offer === null ? null : ['guest' => false, 'balance' => $offer['balance'], 'max' => $offer['max'], 'points' => $points, 'reason' => $offer['reason']];
    }

    /**
     * What is left of every line of the order part after the automatic discounts and the promo code.
     *
     * @return array<int, int>
     */
    public static function pointsRests(CartSummary $summary, ?CartPricingResult $pricing): array
    {
        $rests = [];

        foreach ($summary->lines as $line) {
            if ($line->product !== null && ! $line->unavailable && $line->target !== CheckoutChoice::Reservation) {
                $rests[$line->item->id] = max(0, $line->lineTotal - ($pricing?->lineDiscount($line->item->id) ?? 0));
            }
        }

        ksort($rests);

        return $rests;
    }
}
