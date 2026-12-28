<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\DiscountFloor;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartService;
use Illuminate\Support\Facades\DB;

/*
 * BN-72, BT-04: with a choosable bundle in either role, «Вместе дешевле» never promises more than the cart gives for
 * any choice.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** @return array{int, bool}|null the promised benefit of an offer in kopecks and whether it says «от» */
function cardBenefit(string $html, Product $offer): ?array
{
    if (preg_match('/data-together-offer="'.$offer->id.'".*?data-together-benefit[^>]*>([^<]*)</su', $html, $match) !== 1) {
        return null;
    }

    $text = html_entity_decode($match[1]);

    return [(int) preg_replace('/\D/u', '', $text) * 100, str_contains($text, 'от ')];
}

function cartAutoDiscount(Cart $cart): int
{
    return app(CartPricing::class)->for($cart->refresh(), app(CartService::class)->summary($cart->refresh()))->autoDiscount();
}

/**
 * A scarf (500) and a T-shirt S (1 000) or XL (1 500) for a fixed 1 600: with S no cheaper than its parts it is not
 * «discounted», with XL it is.
 *
 * @return array{bundle: Product, shirt: Product, s: ProductVariant, xl: ProductVariant}
 */
function fixedChoiceSet(): array
{
    choiceOn();
    $scarf = sellable(['name' => 'Шарф', 'base_price' => '500.00', 'stock_qty' => 20]);
    $size = optionWith('Размер', ['S', 'XL']);
    $shirt = variantCard(['name' => 'Футболка', 'base_price' => '1000.00'], $size);
    $s = variantOf($shirt, [$size->values[0]], ['base_price' => '1000.00', 'stock_qty' => 5, 'sort_order' => 0]);
    $xl = variantOf($shirt, [$size->values[1]], ['base_price' => '1500.00', 'stock_qty' => 5, 'sort_order' => 1]);
    $bundle = makeChoiceBundle([['unit' => 'p:'.$scarf->id, 'qty' => 1], ['unit' => 'c:'.$shirt->id, 'qty' => 1]], ['name' => 'Набор', 'base_price' => '1600.00'], BundlePriceMode::Fixed, null);

    return compact('bundle', 'shirt', 's', 'xl');
}

it('promises for a choosable companion no more than its worst choice gives under the cost floor', function (bool $priced): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet([5, 5, 5]);
    DB::table('product_variants')->where('product_id', $shirt->id)->update(['cost_price' => '1000.00']);
    DB::table('product_variants')->where('id', $l->id)->update(['cost_price' => '1450.00']);
    DB::table('products')->where('sku', 'SCARF')->update(['cost_price' => '600.00']);
    bundlesOn(['bundle_counts_as_discounted' => $priced]);
    discountsOn(DiscountFloor::Cost);
    togetherOn();
    $ball = sellable(['name' => 'Мяч', 'base_price' => '900.00']);
    togetherRule($ball, [$bundle], ['value' => '50.00', 'applies_to_discounted' => true]);

    $promised = cardBenefit((string) $this->get('/product/'.$ball->slug)->assertOk()->getContent(), $bundle);

    expect($promised)->toBe([65000, true]);

    foreach ([$s, $m, $l] as $variant) {
        $cart = cartWith($ball->refresh());
        app(CartService::class)->add($cart, $bundle->refresh(), 1, null, [$shirt->id => $variant->id]);
        expect(cartAutoDiscount($cart))->toBeGreaterThanOrEqual($promised[0]);
    }
})->with([false, true]);

it('hides a choosable companion that some choice gets nothing for', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'xl' => $xl] = fixedChoiceSet();
    discountsOn();
    togetherOn();
    $ball = sellable(['name' => 'Мяч', 'base_price' => '900.00']);
    togetherRule($ball, [$bundle], ['value' => '20.00', 'applies_to_discounted' => false]);

    expect(cardBenefit((string) $this->get('/product/'.$ball->slug)->getContent(), $bundle))->toBeNull();

    $discounts = [];

    foreach ([$s, $xl] as $variant) {
        $cart = cartWith($ball->refresh());
        app(CartService::class)->add($cart, $bundle->refresh(), 1, null, [$shirt->id => $variant->id]);
        $discounts[] = cartAutoDiscount($cart);
    }

    // The cart does give it with S, the card just does not promise it; no hint either.
    expect($discounts)->toBe([32000, 0])
        ->and(app(CartPricing::class)->for($cart = cartWith($ball->refresh()), app(CartService::class)->summary($cart))->togetherHints)->toBe([]);
});

it('adds both of a choosable main product only for a choice that gets the discount', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'xl' => $xl] = fixedChoiceSet();
    discountsOn();
    togetherOn();
    $cap = sellable(['name' => 'Кепка', 'base_price' => '700.00']);
    togetherRule($bundle, [$cap], ['value' => '20.00', 'applies_to_discounted' => false]);

    expect(cardBenefit((string) $this->get('/product/'.$bundle->slug)->getContent(), $cap))->toBeNull();

    $data = ['product_id' => $bundle->id, 'companion_id' => $cap->id];
    $this->postJson('/cart/together', [...$data, 'choice' => [$shirt->id => $xl->id]])->assertStatus(422)
        ->assertJsonPath('message', __('discounts.together.not_offered'));
    expect(Cart::query()->count())->toBe(0);

    $this->postJson('/cart/together', [...$data, 'choice' => [$shirt->id => $s->id]])->assertOk();
    expect(cartAutoDiscount(Cart::query()->sole()))->toBe(14000);
});

it('shows the smallest benefit of a choosable main product with «от»', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet([5, 5, 5]);
    DB::table('product_variants')->where('product_id', $shirt->id)->update(['cost_price' => '1000.00']);
    DB::table('product_variants')->where('id', $l->id)->update(['cost_price' => '1450.00']);
    DB::table('products')->where('sku', 'SCARF')->update(['cost_price' => '600.00']);
    discountsOn(DiscountFloor::Cost);
    togetherOn();
    $cap = sellable(['name' => 'Кепка', 'base_price' => '900.00']);
    // The bundle is both the main product and the discounted row of the pair rule.
    togetherRule($bundle, [$cap], ['value' => '50.00', 'applies_to_discounted' => true]);

    $promised = cardBenefit((string) $this->get('/product/'.$bundle->slug)->getContent(), $cap);
    expect($promised)->not->toBeNull();

    foreach ([$s, $m, $l] as $variant) {
        $cart = Cart::factory()->create();
        app(CartService::class)->addTogether($cart, $bundle->refresh(), $cap->refresh(), null, [$shirt->id => $variant->id]);
        expect(cartAutoDiscount($cart))->toBeGreaterThanOrEqual($promised[0]);
    }
});

it('offers no upsell of a choosable bundle while the choice is off, whatever its cache says (BN-56)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt] = choiceSet();
    bundlesOn(['bundle_show_on_parts' => true]);
    expect((string) $this->get('/product/'.$shirt->slug)->getContent())->toContain('data-related="in-bundles"');

    bundlesOn(['bundle_choice_enabled' => false]);
    expect($bundle->refresh()->bundle_issue)->toBeNull()
        ->and((string) $this->get('/product/'.$shirt->slug)->getContent())->not->toContain('data-related="in-bundles"');
});
