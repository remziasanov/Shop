<?php

declare(strict_types=1);

use App\Enums\PromoFailure;
use App\Enums\PromoScope;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\DiscountRuleTarget;
use App\Models\Product;
use App\Models\PromoCode;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartPricingResult;
use App\Services\Cart\CartService;

/**
 * DS-04, DS-12: the edge cases of the choice between the code and the automatic discounts.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    discountsOn();
    $this->product = sellable(['base_price' => '1000.00', 'stock_qty' => 50]);
});

function priced(Product $product, ?string $code = null, int $qty = 1): CartPricingResult
{
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($product, $qty)->create(['cart_id' => $cart->id]);
    $cart->forceFill(['promo_code' => $code])->save();

    return app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart));
}

it('takes the variant without the code on a tie (DS-12)', function (): void {
    discountRule(['value' => '10.00']);
    PromoCode::factory()->create(['code' => 'SAME', 'value' => '10']);
    $result = priced($this->product, 'SAME');

    expect($result->promo?->failure)->toBe(PromoFailure::AutoDiscountBetter)->and($result->discount())->toBe(10000);
});

it('lets a free delivery code combine with every automatic discount (DS-12)', function (): void {
    discountRule(['value' => '10.00']);
    PromoCode::factory()->freeDelivery()->create(['code' => 'SHIP']);
    $result = priced($this->product, 'SHIP');

    expect($result->promo?->isApplied())->toBeTrue()->and($result->promo?->freeDelivery)->toBeTrue()->and($result->autoDiscount())->toBe(10000);
});

it('keeps the reason of a code that is invalid by itself (DS-12)', function (): void {
    discountRule(['value' => '10.00']);
    PromoCode::factory()->create(['code' => 'DEAD', 'value' => '50', 'is_active' => false]);
    $result = priced($this->product, 'DEAD');

    expect($result->promo?->failure)->toBe(PromoFailure::Inactive)->and($result->discount())->toBe(10000);
});

it('shows a code as beaten when the discounts leave it nothing to add (DS-12, PM-06)', function (): void {
    $this->product->forceFill(['compare_at_price' => '2000.00'])->save();
    discountRule(['value' => '80.00', 'applies_to_discounted' => true, 'combines_with_promo' => true]);
    // The code alone beats the shop's promotion (60 % of 2000 = 800 < 1000) but not the remainder of 200.
    PromoCode::factory()->create(['code' => 'BIG', 'value' => '60', 'applies_to_discounted' => true]);
    $result = priced($this->product->refresh(), 'BIG');

    expect($result->autoDiscount())->toBe(80000)->and($result->promo?->failure)->toBe(PromoFailure::AutoDiscountBetter);
});

it('removes the target of a deleted category or product and then does nothing (DS-04)', function (): void {
    $category = Category::factory()->create();
    $rule = discountRule(['scope' => PromoScope::Categories], [$category->id]);
    $byProduct = discountRule(['scope' => PromoScope::Products], [$this->product->id]);

    $category->delete();
    $this->product->delete();
    expect(DiscountRuleTarget::query()->where('discount_rule_id', $rule->id)->count())->toBe(0)
        // A soft deleted product may come back.
        ->and(DiscountRuleTarget::query()->where('discount_rule_id', $byProduct->id)->count())->toBe(1);

    $this->product->forceDelete();
    expect(DiscountRuleTarget::query()->count())->toBe(0);
});

it('covers subcategories of a category target (DS-04)', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $this->product->forceFill(['category_id' => $child->id])->save();
    $rule = discountRule(['scope' => PromoScope::Categories], [$parent->id]);

    expect(priced($this->product->refresh())->autoDiscount())->toBe(10000);

    $rule->forceFill(['include_subcategories' => false])->save();
    expect(priced($this->product)->autoDiscount())->toBe(0);
});
