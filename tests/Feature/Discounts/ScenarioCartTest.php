<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Enums\PromoFailure;
use App\Enums\SalesMode;
use App\Exceptions\CartChangedException;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartPricingResult;
use App\Services\Cart\CartService;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Scenario 38 of TZ section 38 to the kopeck: cart, variants with a promo code, order snapshot (DS-08…DS-15, DS-18).
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    $this->data = scenario38();
});

function cartOf(array $rows, ?string $code = null): Cart
{
    $cart = Cart::factory()->create();

    foreach ($rows as [$product, $qty]) {
        CartItem::factory()->forProduct($product, $qty)->create(['cart_id' => $cart->id]);
    }

    if ($code !== null) {
        $cart->forceFill(['promo_code' => $code])->save();
    }

    return $cart;
}

function pricingOf(Cart $cart, OrderChannel $channel = OrderChannel::Web): CartPricingResult
{
    return app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart), $channel);
}

function rulesAmounts(CartPricingResult $pricing): array
{
    return array_column($pricing->rows(), 'amount', 'label');
}

it('gives «2+1» to the socks and «−300» to the shirts, with a hint to the next step (DS-08, DS-09, DS-14)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $pricing = pricingOf(cartOf([[$socks, 3], [$shirt, 2]]));

    expect($pricing->autoDiscount())->toBe(55000)
        ->and(rulesAmounts($pricing))->toBe(['Скидка «2+1 на носки»' => 25000, 'Скидка «−300 ₽ от 3 000 ₽»' => 30000])
        ->and($pricing->hint)->toBe('Добавьте товаров ещё на 270'."\u{00A0}".'₽ — и получите скидку 10 %');
});

it('switches the shirts to «−10 %» from 5 000 ₽ and leaves «−300» without rows (DS-09)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $pricing = pricingOf(cartOf([[$socks, 3], [$shirt, 3]]));

    expect($pricing->autoDiscount())->toBe(84700)
        ->and(rulesAmounts($pricing))->toBe(['Скидка «2+1 на носки»' => 25000, 'Скидка «−10 % от 5 000 ₽»' => 59700])
        ->and(672000 - $pricing->discount())->toBe(587300);
});

it('keeps a losing code in the cart with the reason and takes the better variant (DS-12)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $mini = pricingOf(cartOf([[$socks, 3], [$shirt, 3]], 'MINI5'));

    expect($mini->promo?->failure)->toBe(PromoFailure::AutoDiscountBetter)
        ->and($mini->discount())->toBe(84700)
        ->and($mini->partial)->toBeFalse();

    $spring = pricingOf(cartOf([[$socks, 3], [$shirt, 3]], 'SPRING10'));

    // −300 split 33.48 / 266.52 and 10 % of the remainders.
    expect($spring->promo?->isApplied())->toBeTrue()
        ->and($spring->autoDiscount())->toBe(30000)
        ->and($spring->promoDiscount())->toBe(64200)
        ->and($spring->partial)->toBeTrue()
        ->and(672000 - $spring->discount())->toBe(577800);

    $lines = $spring->discounts->lines;
    expect(array_values($lines))->toBe([3348, 26652]);
});

it('shows the lines and the notes on the cart page (DS-14)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'MINI5');

    Livewire::withCookie('cart', $cart->token)->test(CartPage::class)
        ->assertSee('Скидка «2+1 на носки»')
        ->assertSee('Скидка «−10 % от 5 000 ₽»')
        ->assertSee('Промокод MINI5 не применён: автоматическая скидка выгоднее')
        ->assertDontSee('С промокодом действуют не все');
});

it('writes the same amounts into the order, with the snapshot invariants, without counting the losing code (DS-15, DS-18)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt, 'nth' => $nth] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'MINI5');
    $data = checkoutData();
    $order = app(OrderService::class)->createFromCart($cart, new CheckoutData(
        $data->name, $data->phone, $data->email, $data->deliveryKey, null, $data->paymentKey, null, true, '127.0.0.1', 'Pest', shownDiscount: 84700,
    ));
    $order->load(['items', 'discounts']);

    expect($order->auto_discount)->toBe('847.00')
        ->and($order->items_total)->toBe('6720.00')
        ->and($order->total)->toBe('5873.00')
        ->and($order->promo_code)->toBeNull()
        ->and($order->promo_discount)->toBe('0.00')
        ->and($order->items->sum(fn ($i): float => (float) $i->auto_discount))->toBe(847.0)
        ->and($order->items->pluck('price', 'product_id')->all())->toBe([$socks->id => '250.00', $shirt->id => '1990.00'])
        ->and($order->discounts->pluck('amount')->all())->toBe(['250.00', '597.00'])
        ->and($order->discounts->pluck('position')->all())->toBe([0, 1])
        ->and($order->discounts[0]->discount_rule_id)->toBe($nth->id)
        ->and(PromoRedemption::query()->count())->toBe(0)
        ->and(PromoCode::query()->where('code', 'MINI5')->value('usage_count'))->toBe(0)
        ->and($socks->refresh()->stock_qty)->toBe(97);
});

it('counts a winning code and writes both discounts (DS-12, DS-18)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $order = promoCheckout(cartOf([[$socks, 3], [$shirt, 3]], 'SPRING10'))->load(['items', 'discounts']);

    expect($order->auto_discount)->toBe('300.00')
        ->and($order->promo_discount)->toBe('642.00')
        ->and($order->total)->toBe('5778.00')
        ->and($order->promo_code)->toBe('SPRING10')
        ->and(PromoCode::query()->where('code', 'SPRING10')->value('usage_count'))->toBe(1)
        ->and($order->items->sum(fn ($i): float => (float) $i->promo_discount))->toBe(642.0)
        ->and($order->discounts)->toHaveCount(1);
});

it('returns to the cart when the discount became smaller, and lets a bigger one through (DS-15)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt, 'percent' => $percent] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]]);
    $form = Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)
        ->assertSet('shownDiscount', 84700);
    $this->travel(10)->seconds();
    resetFormGuard();

    // The buyer fills the form, then the rule is switched off: the page still shows the old sum.
    fillCheckout($form);
    $percent->forceFill(['is_active' => false])->save();
    $form->call('submit')->assertRedirect(route('cart'));

    expect(Order::query()->count())->toBe(0)
        ->and(session('cart_changed'))->toBe(['Условия скидки изменились, проверьте заказ']);

    // A shown value below the recalculated one passes.
    $data = checkoutData();
    $order = app(OrderService::class)->createFromCart($cart, new CheckoutData(
        $data->name, $data->phone, $data->email, $data->deliveryKey, null, $data->paymentKey, null, true, '127.0.0.1', 'Pest', shownDiscount: 100,
    ));
    // Without «−10 %»: 2+1 on socks and −300 on shirts.
    expect($order->auto_discount)->toBe('550.00');
});

it('stops the checkout when the total discount fell because the code variant no longer wins (DS-15)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'SPRING10');
    // 300 ₽ automatic and 642 ₽ of the code.
    $form = Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertSet('shownDiscount', 94200);
    $this->travel(10)->seconds();
    resetFormGuard();
    fillCheckout($form);

    // At 5 % the automatic discounts alone win: they are larger than before, the total is smaller.
    PromoCode::query()->where('code', 'SPRING10')->update(['value' => '5.00']);
    $form->call('submit')->assertRedirect(route('cart'));

    expect(Order::query()->count())->toBe(0)
        ->and(session('cart_changed'))->toBe(['Условия скидки изменились, проверьте заказ'])
        ->and(PromoCode::query()->where('code', 'SPRING10')->value('usage_count'))->toBe(0);
});

it('rolls back the counted use when the claimed code gives less than shown (DS-15)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'SPRING10');
    $data = checkoutData();
    $checkout = fn () => app(OrderService::class)->createFromCart($cart, new CheckoutData(
        $data->name, $data->phone, $data->email, $data->deliveryKey, null, $data->paymentKey, null, true, '127.0.0.1', 'Pest', shownDiscount: 100000,
    ));

    expect($checkout)->toThrow(CartChangedException::class)
        ->and(PromoCode::query()->where('code', 'SPRING10')->value('usage_count'))->toBe(0)
        ->and(PromoRedemption::query()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('refuses the code variant when the claimed code no longer beats the automatic discounts (DS-12)', function (array $change): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'SPRING10');
    $changed = false;
    // The code changes between the evaluation without a lock and the claim; no shown sum is passed.
    DB::listen(function (QueryExecuted $query) use (&$changed, $change): void {
        if (! $changed && preg_match('/from .promo_codes. where .code./', $query->sql)) {
            $changed = true;
            DB::table('promo_codes')->where('code', 'SPRING10')->update($change);
        }
    });

    expect(fn () => promoCheckout($cart))->toThrow(CartChangedException::class, '')
        ->and($changed)->toBeTrue()
        ->and(PromoCode::query()->where('code', 'SPRING10')->value('usage_count'))->toBe(0)
        ->and(Order::query()->count())->toBe(0)
        ->and($cart->refresh()->promo_code)->toBe('SPRING10');
})->with([
    'lowered to 5 %' => [['value' => '5.00']],
    'nothing left to take' => [['value' => '0.00']],
    'turned into free delivery' => [['type' => 'free_delivery', 'value' => null]],
]);

it('removes a code that takes nothing off by itself and then creates the order (DS-12, DS-15)', function (): void {
    $sale = sellable(['base_price' => '1000.00', 'compare_at_price' => '1250.00', 'stock_qty' => 10]);
    discountRule(['value' => '10.00', 'applies_to_discounted' => true, 'priority' => 1]);
    // «Лучшая цена»: 10 % of 1 250 ₽ is 1 125 ₽, above the price of the promotion.
    PromoCode::factory()->create(['code' => 'BEST', 'value' => '10', 'applies_to_discounted' => true]);
    $cart = cartOf([[$sale, 1]], 'BEST');

    expect(fn () => promoCheckout($cart))->toThrow(CartChangedException::class)
        ->and($cart->refresh()->promo_code)->toBeNull()
        ->and(Order::query()->count())->toBe(0);

    $order = promoCheckout($cart);

    expect($order->auto_discount)->toBe('100.00')
        ->and($order->promo_code)->toBeNull()
        ->and($order->total)->toBe('900.00')
        ->and(PromoCode::query()->where('code', 'BEST')->value('usage_count'))->toBe(0);
});

it('refuses a code that changed from free delivery to a percent while it was claimed (DS-12)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    PromoCode::factory()->freeDelivery()->create(['code' => 'FREE']);
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'FREE');
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed): void {
        if (! $changed && preg_match('/from .promo_codes. where .code./', $query->sql)) {
            $changed = true;
            DB::table('promo_codes')->where('code', 'FREE')->update(['type' => 'percent', 'value' => '10.00']);
        }
    });

    expect(fn () => promoCheckout($cart))->toThrow(CartChangedException::class)
        ->and(Order::query()->count())->toBe(0)
        ->and(PromoCode::query()->where('code', 'FREE')->value('usage_count'))->toBe(0)
        ->and($cart->refresh()->promo_code)->toBe('FREE');

    // The change made inside the refused transaction was rolled back with it; make it for good. The next attempt
    // chooses the variant for the percent code: 300 ₽ and 642 ₽.
    PromoCode::query()->where('code', 'FREE')->update(['type' => 'percent', 'value' => '10.00']);
    $order = promoCheckout($cart);

    expect($order->auto_discount)->toBe('300.00')->and($order->promo_discount)->toBe('642.00');
});

it('gives nothing to a wholesale group that is not listed and follows the channel (DS-06, DS-17)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]]);
    $wholesale = CustomerGroup::factory()->create();
    app(ViewerContext::class)->actingAs($wholesale);

    expect(pricingOf($cart)->autoDiscount())->toBe(0);

    app(ViewerContext::class)->actingAs(null);
    discountRule(['public_name' => 'Только Telegram', 'value' => '50.00', 'channels' => ['telegram'], 'priority' => 1]);

    expect(pricingOf($cart, OrderChannel::Telegram)->autoDiscount())->toBeGreaterThan(84700)
        ->and(pricingOf($cart)->autoDiscount())->toBe(84700);
});

it('discounts nothing on rows that go to a reservation (DS-07)', function (): void {
    ['shirt' => $shirt] = $this->data;
    $shirt->forceFill(['sales_mode' => SalesMode::Reservation])->save();
    sales(['reservation_via_cart' => true]);
    $cart = cartOf([[$shirt, 3]]);

    expect(pricingOf($cart)->autoDiscount())->toBe(0);
});

it('does nothing and reads no rule table while the switch is off (DS-01)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    discountsOn(enabled: false);
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'MINI5');

    DB::enableQueryLog();
    $pricing = pricingOf($cart);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($pricing->autoDiscount())->toBe(0)
        ->and($pricing->promoDiscount())->toBe(33600)
        ->and(preg_grep('/discount_rule/', $queries))->toBe([]);

    $order = promoCheckout($cart);
    expect($order->auto_discount)->toBe('0.00')->and($order->total)->toBe('6384.00')->and($order->discounts()->count())->toBe(0);
});

it('keeps the thresholds on the sum before the discounts (DS-08)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    sales(['min_order_amount' => 672000]);
    PromoCode::factory()->create(['code' => 'MIN', 'value' => '50', 'min_order_amount' => '6720.00']);
    $cart = cartOf([[$socks, 3], [$shirt, 3]], 'MIN');
    $summary = app(CartService::class)->summary($cart);

    expect($summary->minOrderMissing)->toBe(0)
        ->and(pricingOf($cart)->promo?->isApplied())->toBeTrue();

    expect(promoCheckout($cart)->items_total)->toBe('6720.00');
});

it('uses no more than three extra queries on a cold cache and none on a warm one (DS-13, NF-92)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]]);
    $summary = app(CartService::class)->summary($cart);
    $count = function () use ($cart, $summary): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CartPricing::class)->for($cart, $summary);
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    app(DiscountRuleRepository::class)->bump();
    $cold = $count();
    $warm = $count();

    expect(count(preg_grep('/discount_rule/', $cold)))->toBeLessThanOrEqual(3)
        ->and(preg_grep('/discount_rule/', $warm))->toBe([]);
});

it('drops the cached rules when a rule or the settings change (DS-13)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt, 'nth' => $nth] = $this->data;
    $cart = cartOf([[$socks, 3], [$shirt, 3]]);
    expect(pricingOf($cart)->autoDiscount())->toBe(84700);

    $nth->forceFill(['is_active' => false])->save();
    expect(pricingOf($cart)->autoDiscount())->toBe(67200);

    discountsOn(enabled: false);
    expect(pricingOf($cart)->autoDiscount())->toBe(0);
});
