<?php

declare(strict_types=1);

use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\DiscountRules\Pages\CreateDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\ListDiscountRules;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Product;
use App\Models\ProductRelation;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Bundles\BundleAllocator;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartPricingResult;
use App\Services\Cart\CartService;
use App\Services\Discounts\AppliedRule;
use App\Services\Discounts\DiscountEngine;
use App\Services\Discounts\DiscountRuleData;
use App\Services\Discounts\DiscountRulePreview;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Discounts\DiscountRuleStats;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Settings\CatalogSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * BT-01…BT-13: «Купите вместе».
 */

beforeEach(function (): void {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function cartHintTexts(Cart $cart): array
{
    $summary = app(CartService::class)->summary($cart->refresh());

    return array_column(app(CartPricing::class)->for($cart, $summary)->togetherHints, 'text');
}

function lastCart(): Cart
{
    return Cart::query()->latest('id')->firstOrFail();
}

it('shows the block with the buyer prices and hides the companion from «С этим покупают» (BT-04)', function (): void {
    ['phone' => $phone, 'case' => $case, 'glass' => $glass] = phoneSet();
    ProductRelation::factory()->create(['product_id' => $phone->id, 'related_product_id' => $case->id, 'type' => 'bought_together']);

    $html = (string) $this->get('/product/'.$phone->slug)->assertOk()->getContent();

    expect($html)->toContain('data-together', 'data-together-offer="'.$case->id.'"', 'data-together-offer="'.$glass->id.'"',
        '960', '25'."\u{202F}".'950', 'Добавить оба в корзину')
        ->and(substr_count($html, 'data-related="bought-together"'))->toBe(0);
});

it('has no block, hint or discount while either switch is off (BT-01)', function (): void {
    ['phone' => $phone, 'case' => $case, 'rule' => $rule] = phoneSet();
    $cart = cartWith($phone, $case);

    foreach ([[true, false], [false, true]] as [$together, $discounts]) {
        togetherOn($together);
        discountsOn(enabled: $discounts);
        // No bump(): the switches alone must act on the cached rules.
        $summary = app(CartService::class)->summary($cart->refresh());

        expect((string) $this->get('/product/'.$phone->slug)->getContent())->not->toContain('data-together')
            ->and(app(CartPricing::class)->for($cart, $summary)->autoDiscount())->toBe(0)
            ->and(cartHintTexts(cartWith($phone)))->toBe([])
            ->and(DiscountRule::query()->whereKey($rule->id)->exists())->toBeTrue();
    }
});

it('adds no query without a matching rule and at most three with one (BT-09)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    $other = sellable(['name' => 'Без правила']);
    $count = function (string $url): int {
        $this->get($url);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    togetherOn(false);
    $plainOther = $count('/product/'.$other->slug);
    $plainPhone = $count('/product/'.$phone->slug);
    togetherOn();

    expect($count('/product/'.$other->slug))->toBe($plainOther)
        ->and($count('/product/'.$phone->slug) - $plainPhone)->toBeLessThanOrEqual(3);

    // The same with a cart (the label of the button is asked in the companion query) and group prices.
    $cart = cartWith($phone);
    $this->withCookie('cart', $cart->token);
    togetherOn(false);
    $plainPhone = $count('/product/'.$phone->slug);
    togetherOn();

    expect($count('/product/'.$phone->slug) - $plainPhone)->toBeLessThanOrEqual(3)
        ->and((string) $this->get('/product/'.$phone->slug)->getContent())->toContain('Добавить со скидкой')->not->toContain('Добавить оба в корзину');
});

it('is shown to the groups and the channel of the rule only (BT-04, DS-06)', function (): void {
    ['phone' => $phone, 'rule' => $rule] = phoneSet();
    $rule->groups()->sync([CustomerGroup::factory()->create()->id]);
    app(DiscountRuleRepository::class)->bump();
    expect((string) $this->get('/product/'.$phone->slug)->getContent())->not->toContain('data-together');

    $rule->groups()->sync([CustomerGroup::guest()->id]);
    $rule->forceFill(['channels' => ['telegram']])->save();
    app(DiscountRuleRepository::class)->bump();
    expect((string) $this->get('/product/'.$phone->slug)->getContent())->not->toContain('data-together');
});

it('adds both in one action and takes the discount away without the main product (BT-05, BT-06)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertOk();
    $cart = lastCart();

    $lines = CartItem::query()->where('cart_id', $cart->id)->pluck('qty', 'product_id')->all();
    $pricing = fn (): int => app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart->refresh()))->autoDiscount();

    expect($lines)->toBe([$phone->id => 1, $case->id => 1])->and($pricing())->toBe(24000);

    app(CartService::class)->remove($cart, $phone->id);

    expect($pricing())->toBe(0);
});

it('adds neither when one of the two cannot be added (BT-05)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    $case->forceFill(['stock_qty' => 0])->save();

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertStatus(422);

    expect(CartItem::query()->count())->toBe(0);

    // The whole stock of the companion is in the cart already: nothing is added either.
    $case->forceFill(['stock_qty' => 1])->save();
    $cart = cartWith($case);
    $this->withCredentials()->withCookie('cart', $cart->token)->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertStatus(422);

    expect(CartItem::query()->where('cart_id', $cart->id)->pluck('product_id')->all())->toBe([$case->id]);
});

it('adds only the companion when the main product is in the cart (BT-05)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    $cart = cartWith($phone);

    $this->withCredentials()->withCookie('cart', $cart->token)->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertOk();

    expect(CartItem::query()->where('cart_id', $cart->id)->pluck('qty', 'product_id')->all())->toBe([$phone->id => 1, $case->id => 1]);
});

it('refuses a pair the rule does not offer and takes no price from the request (BT-05, NF-143)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    $other = sellable(['name' => 'Чужой']);

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $other->id])->assertStatus(422);
    $this->postJson('/cart/together', ['product_id' => $case->id, 'companion_id' => $phone->id])->assertStatus(422);
    togetherOn(false);
    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertStatus(422);

    expect(CartItem::query()->count())->toBe(0);
    togetherOn();

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id, 'price' => 1, 'qty' => 50])->assertOk();

    expect(CartItem::query()->orderBy('id')->pluck('qty')->all())->toBe([1, 1])
        ->and(CartItem::query()->orderByDesc('id')->value('price_at_add'))->toBe('1200.00');
});

it('works without JavaScript and limits the rate (BT-05, NF-143)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();

    $this->from('/product/'.$phone->slug)->post('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])
        ->assertRedirect('/product/'.$phone->slug)->assertSessionHas('cart_flash');

    foreach (range(1, 29) as $i) {
        $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id]);
    }

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertStatus(429);
});

it('hints the companion only with the main product and without any companion (BT-06)', function (): void {
    ['phone' => $phone, 'case' => $case, 'glass' => $glass] = phoneSet();

    expect(cartHintTexts(cartWith($phone)))->toBe(['Добавьте «Чехол» — скидка 20 %'])
        ->and(cartHintTexts(cartWith($phone, $glass)))->toBe([])
        ->and(cartHintTexts(cartWith($case)))->toBe([]);

    // At most two hints, one per rule.
    foreach (['A', 'B'] as $name) {
        togetherRule($phone, [sellable(['name' => $name])], ['stackable' => true]);
    }

    expect(cartHintTexts(cartWith($phone)))->toHaveCount(2);
});

it('keeps the discount in the order, recalculates it in the editor and counts the pairs (BT-07, BT-11)', function (): void {
    ['phone' => $phone, 'case' => $case, 'rule' => $rule] = phoneSet();
    $order = app(OrderService::class)->createFromCart(cartWith($phone, $case), checkoutData());
    $line = $order->items->firstWhere('product_id', $case->id);

    expect((string) $line->auto_discount)->toBe('240.00')
        ->and($order->discounts()->sole()->name)->toBe('Чехол к телефону')
        ->and($order->discounts()->sole()->units)->toBe(1)
        ->and(app(DiscountRuleStats::class)->since([$rule->id], now()->subDay()))->toBeArray();

    // The promise survives the switch (DS-19); without the phone the discount of the case goes.
    togetherOn(false);
    $admin = User::factory()->admin()->create();
    $data = EditData::fromOrder($order->load('items'));
    app(OrderEditor::class)->apply($order->id, (int) $order->version, $data->with(['items' => [EditItem::fromItem($line)]]), $admin);

    expect((string) $line->refresh()->auto_discount)->toBe('0.00')
        ->and($order->discounts()->sole()->units)->toBe(0)
        ->and((string) $order->refresh()->auto_discount)->toBe('0.00');
});

it('saves the two lists of the rule and checks them on the server (BT-02, BT-08, BT-12)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    DiscountRule::query()->delete();
    $this->actingAs(User::factory()->admin()->create());
    $state = ['name' => 'Пара', 'is_active' => true, 'type' => DiscountRuleType::Together->value, 'value' => '20', 'scope' => 'products', 'product_ids' => [$phone->id],
        'companion_ids' => [$case->id], 'group_ids' => [CustomerGroup::guest()->id], 'priority' => 5];

    Livewire::test(CreateDiscountRule::class)->fillForm($state)->call('create')->assertHasNoFormErrors();
    $rule = DiscountRule::query()->sole();

    expect($rule->targets->pluck('role')->all())->toBe([DiscountTargetRole::Scope, DiscountTargetRole::Companion])
        ->and(app(DiscountRuleSaver::class)->formState($rule)['companion_ids'])->toBe([$case->id])
        ->and(DiscountRuleData::fromModel($rule)->companionIds)->toBe([$case->id]);

    Livewire::test(ListDiscountRules::class)->assertSee('Купите вместе: −20 %');
    Livewire::test(EditProduct::class, ['record' => $phone->getRouteKey()])->assertSee('Участвует в правилах «Купите вместе»');

    foreach ([['companion_ids' => []], ['companion_ids' => [999999]], ['scope' => 'all'], ['value' => '101']] as $wrong) {
        Livewire::test(CreateDiscountRule::class)->fillForm([...$state, ...$wrong])->call('create')->assertHasFormErrors();
    }

    // Removing the product removes its target; the rule then has no targets.
    $case->forceDelete();
    expect(DiscountRuleData::fromModel($rule->refresh()->load('targets'))->hasTargets())->toBeFalse();
});

it('offers the kind only while the feature works and keeps the rights (BT-01, NF-139)', function (): void {
    ['rule' => $rule] = phoneSet();
    togetherOn(false);
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(CreateDiscountRule::class)->assertFormFieldExists('type', fn ($field): bool => ! array_key_exists('together', $field->getOptions()));

    expect(fn () => app(DiscountRuleSaver::class)->save(null, ['name' => 'X', 'type' => 'together'], User::factory()->admin()->create()))
        ->toThrow(ValidationException::class);

    $manager = User::factory()->manager()->create();

    expect(fn () => app(DiscountRuleSaver::class)->setActive($rule, false, $manager))->toThrow(AuthorizationException::class);
});

it('shows the state of the automatic discounts on the settings tab and saves the switches (BT-01)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageCatalogSettings::class)->assertSee('Функция не работает: автоматические скидки выключены.')
        ->fillForm(['together_enabled' => true, 'together_card_limit' => 2, 'bundle_show_on_parts' => true])->call('save')->assertHasNoFormErrors();

    $settings = app(CatalogSettings::class)->refresh();

    expect([$settings->together_enabled, $settings->together_card_limit, $settings->bundle_show_on_parts])->toBe([true, 2, true]);
});

it('limits the offers of the card (BT-04)', function (): void {
    ['phone' => $phone, 'rule' => $rule] = phoneSet();
    $settings = app(CatalogSettings::class);
    $settings->together_card_limit = 1;
    $settings->save();

    expect(substr_count((string) $this->get('/product/'.$phone->slug)->getContent(), 'data-together-offer'))->toBe(1);
});

it('checks the rule on a sample cart, and not while the feature is off (BT-08)', function (): void {
    ['phone' => $phone, 'case' => $case, 'rule' => $rule] = phoneSet();
    $run = fn (): array => (array) app(DiscountRulePreview::class)->run(
        [['unit' => $phone->id.':0', 'qty' => 1], ['unit' => $case->id.':0', 'qty' => 1]],
        CustomerGroup::guest()->id, OrderChannel::Web, now(), null, app(DiscountRuleSaver::class)->draft(app(DiscountRuleSaver::class)->formState($rule), $rule),
    );

    expect($run()['rules'])->toHaveCount(1);
    togetherOn(false);
    expect($run()['rules'])->toBe([]);
});

/** @return array{benefit: string, together: string}|null what the card offers for a companion */
function cardOffer(Product $main, Product $companion): ?array
{
    $html = (string) test()->get('/product/'.$main->slug)->assertOk()->getContent();
    $from = strpos($html, 'data-together-offer="'.$companion->id.'"');

    if ($from === false) {
        return null;
    }

    $offer = substr($html, $from, (int) strpos($html, '</li>', $from) - $from);
    preg_match('/data-together-benefit[^>]*>\s*Выгода: ([^<]+)</u', $offer, $benefit);
    preg_match('/data-together-sum>.*?<span[^>]*>([^<]+)</su', $offer, $together);

    return ['benefit' => trim($benefit[1]), 'together' => trim($together[1])];
}

function cartResult(Product ...$products): CartPricingResult
{
    $cart = cartWith(...$products);

    return app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart->refresh()));
}

/** Kopecks the «together» rules give in this cart. */
function togetherInCart(Product ...$products): int
{
    return array_sum(array_map(
        fn (AppliedRule $applied): int => $applied->rule->type === DiscountRuleType::Together ? $applied->amount : 0,
        cartResult(...$products)->discounts->rules,
    ));
}

it('offers nothing when an earlier rule that does not stack takes the companion (BT-04, DS-09)', function (): void {
    ['phone' => $phone, 'case' => $case, 'glass' => $glass] = phoneSet();
    discountRule(['value' => '5.00', 'scope' => PromoScope::Products, 'priority' => 1], [$case->id]);

    expect(togetherInCart($phone, $case))->toBe(0)
        ->and(cardOffer($phone, $case))->toBeNull()
        ->and(togetherInCart($phone, $glass))->toBe(12000)
        ->and(cardOffer($phone, $glass)['benefit'])->toBe(Money::format(12000));

    $rows = CartItem::query()->count();
    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertStatus(422);
    expect(CartItem::query()->count())->toBe($rows);
});

it('has no block under a «sale on everything» that does not stack (BT-04, DS-09)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    discountRule(['value' => '10.00', 'scope' => PromoScope::All, 'priority' => 1]);

    expect(togetherInCart($phone, $case))->toBe(0)
        ->and((string) $this->get('/product/'.$phone->slug)->getContent())->not->toContain('data-together');
});

it('shows the amount the cart gives on the remainder when both rules stack (BT-04, DS-09)', function (): void {
    ['phone' => $phone, 'case' => $case, 'rule' => $rule] = phoneSet();
    $rule->forceFill(['stackable' => true])->save();
    discountRule(['value' => '10.00', 'scope' => PromoScope::All, 'priority' => 1, 'stackable' => true]);
    app(DiscountRuleRepository::class)->bump();

    // 20 % of the 1 080 ₽ left by the sale.
    expect(togetherInCart($phone, $case))->toBe(21600)
        ->and(cardOffer($phone, $case))->toBe(['benefit' => Money::format(21600), 'together' => Money::format(2499000 + 120000 - 21600)]);
});

it('calls the button «со скидкой» only while one more companion adds to the discount (BT-05)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    $label = function (Cart $cart) use ($phone): string {
        $html = (string) $this->withCookie('cart', $cart->token)->get('/product/'.$phone->slug)->getContent();
        preg_match('/data-action="together"[^>]*>\s*([^<]+?)\s*</u', $html, $match);

        return $match[1];
    };

    expect($label(cartWith($phone)))->toBe('Добавить со скидкой')
        ->and($label(cartWith($phone, $case)))->toBe('Добавить в корзину');
});

it('combines with a promo code in both variants of DS-12 (BT-03)', function (): void {
    ['phone' => $phone, 'case' => $case, 'rule' => $rule] = phoneSet();
    $rule->forceFill(['combines_with_promo' => true])->save();
    app(DiscountRuleRepository::class)->bump();
    PromoCode::factory()->create(['code' => 'TEN', 'value' => '10']);
    $cart = cartWith($phone, $case);
    $cart->forceFill(['promo_code' => 'TEN'])->save();

    $result = app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart->refresh()));

    // The pair discount stays and the code takes 10 % of what is left.
    expect($result->autoDiscount())->toBe(24000)->and($result->promoDiscount())->toBe(259500);
});

it('decides the offer by each variant of the main product (BT-04)', function (): void {
    ['case' => $case] = phoneSet();
    $colour = optionWith('Цвет', ['красный', 'синий']);
    $card = variantCard([], $colour);
    $plain = variantOf($card, [$colour->values[0]], ['stock_qty' => 9, 'base_price' => '1000.00']);
    $sale = variantOf($card, [$colour->values[1]], ['stock_qty' => 9, 'base_price' => '1000.00', 'compare_at_price' => '1500.00']);
    DiscountRule::query()->get()->each->delete();
    togetherRule($card->refresh(), [$case]);
    $block = function (ProductVariant $variant) use ($card): string {
        $html = (string) $this->get('/product/'.$card->refresh()->slug.'?variant='.$variant->id)->getContent();

        return substr($html, (int) strpos($html, 'data-together '), 600);
    };

    expect($block($plain))->not->toContain('display: none')
        ->and($block($sale))->toContain('display: none');

    $this->postJson('/cart/together', ['product_id' => $card->id, 'companion_id' => $case->id, 'variant_id' => $sale->id])->assertStatus(422);
    $this->postJson('/cart/together', ['product_id' => $card->id, 'companion_id' => $case->id, 'variant_id' => $plain->id])->assertOk();
});

it('calculates pairs and shares without the database (NF-147)', function (): void {
    foreach ([DiscountEngine::class, BundleAllocator::class] as $class) {
        $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

        expect($source)->not->toContain('DB::', 'Illuminate\\Database', 'Illuminate\\Support\\Facades', 'App\\Models', '::query(');
    }
});

it('shows a bundle companion under the cost floor exactly as the cart counts it (DS-11, BN-22)', function (): void {
    ['phone' => $phone, 'case' => $case, 'glass' => $glass] = phoneSet();
    bundlesOn(['bundle_counts_as_discounted' => false]);
    $case->forceFill(['cost_price' => '1000.00'])->save();
    $glass->forceFill(['cost_price' => '500.00'])->save();
    // Price 1 620 ₽ (1 800 − 10 %), the parts cost 1 500 ₽: 120 ₽ of room.
    $bundle = makeBundle([[$case->refresh(), 1], [$glass->refresh(), 1]], attributes: ['name' => 'Набор F', 'sku' => 'NBF']);
    DiscountRule::query()->get()->each->delete();
    togetherRule($phone, [$bundle]);
    discountsOn(DiscountFloor::Cost);

    expect(togetherInCart($phone, $bundle->refresh()))->toBe(12000)
        ->and(cardOffer($phone, $bundle)['benefit'])->toBe(Money::format(12000));

    // No room at all: no offer and nothing to add.
    $case->forceFill(['cost_price' => '1100.00'])->save();
    $glass->forceFill(['cost_price' => '520.00'])->save();

    expect(togetherInCart($phone, $bundle))->toBe(0)->and(cardOffer($phone, $bundle))->toBeNull();
    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $bundle->id])->assertStatus(422);
});

it('takes the chosen variant of the main product, not the card, for «already in the cart» (BT-05)', function (): void {
    ['case' => $case] = phoneSet();
    $colour = optionWith('Цвет', ['красный', 'синий']);
    $card = variantCard([], $colour);
    $plain = variantOf($card, [$colour->values[0]], ['stock_qty' => 9, 'base_price' => '1000.00']);
    $sale = variantOf($card, [$colour->values[1]], ['stock_qty' => 9, 'base_price' => '1000.00', 'compare_at_price' => '1500.00']);
    DiscountRule::query()->get()->each->delete();
    togetherRule($card->refresh(), [$case]);
    $cart = Cart::factory()->create();
    CartItem::factory()->forVariant($sale)->create(['cart_id' => $cart->id]);
    $this->withCredentials()->withCookie('cart', $cart->token);

    // The variant in the cart gets no discount, so the chosen one is added with the companion.
    expect((string) $this->get('/product/'.$card->slug.'?variant='.$plain->id)->getContent())->toContain('Добавить оба в корзину');
    $this->postJson('/cart/together', ['product_id' => $card->id, 'companion_id' => $case->id, 'variant_id' => $plain->id])->assertOk();

    expect(CartItem::query()->where('cart_id', $cart->id)->where('product_id', $card->id)->orderBy('variant_id')->pluck('variant_id')->all())->toBe([$plain->id, $sale->id])
        ->and(app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart->refresh()))->autoDiscount())->toBe(24000);

    // A request without a variant takes the one already in the cart and adds no second main product.
    $this->postJson('/cart/together', ['product_id' => $card->id, 'companion_id' => $case->id])->assertStatus(422);
    CartItem::query()->where('cart_id', $cart->id)->where('variant_id', $sale->id)->delete();
    $this->postJson('/cart/together', ['product_id' => $card->id, 'companion_id' => $case->id])->assertOk();

    expect(CartItem::query()->where('cart_id', $cart->id)->where('product_id', $card->id)->sum('qty'))->toEqual(1);
});

it('leaves out of the card a rule that tells the site from the installed app (DS-15)', function (): void {
    ['phone' => $phone, 'case' => $case, 'rule' => $rule] = phoneSet();

    foreach ([['web'], ['pwa']] as $channels) {
        $rule->forceFill(['channels' => $channels])->save();
        app(DiscountRuleRepository::class)->bump();
        expect(cardOffer($phone, $case))->toBeNull();
    }

    // Another rule of the app alone takes the pair there: the card does not promise it either.
    $rule->forceFill(['channels' => null])->save();
    discountRule(['value' => '5.00', 'scope' => PromoScope::All, 'priority' => 1, 'channels' => ['pwa']]);
    app(DiscountRuleRepository::class)->bump();

    expect(cardOffer($phone, $case))->toBeNull();
});

it('gives the better of the automatic discounts and a code that does not combine (DS-12)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();
    PromoCode::factory()->create(['code' => 'MINI', 'value' => '0.5']);
    PromoCode::factory()->create(['code' => 'TEN', 'value' => '10']);
    $pricing = function (string $code) use ($phone, $case): CartPricingResult {
        $cart = cartWith($phone, $case);
        $cart->forceFill(['promo_code' => $code])->save();

        return app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart->refresh()));
    };
    $card = cardOffer($phone, $case)['benefit'];

    // The small code loses: the cart gives what the card shows.
    expect($card)->toBe(Money::format(24000))
        ->and($pricing('MINI')->autoDiscount())->toBe(24000)->and($pricing('MINI')->promoDiscount())->toBe(0)
        // The big code wins: the pair discount goes and the buyer gets more, never less than the card said.
        ->and($pricing('TEN')->autoDiscount())->toBe(0)->and($pricing('TEN')->discount())->toBe(261900);
});

it('shows a companion with variants by the cheapest one that gets the discount (BT-04)', function (): void {
    ['phone' => $phone] = phoneSet();
    $colour = optionWith('Цвет', ['красный', 'синий']);
    $card = variantCard(['name' => 'Чехол V'], $colour);
    variantOf($card, [$colour->values[0]], ['stock_qty' => 9, 'base_price' => '1000.00', 'compare_at_price' => '1500.00']);
    variantOf($card, [$colour->values[1]], ['stock_qty' => 9, 'base_price' => '3000.00']);
    DiscountRule::query()->get()->each->delete();
    togetherRule($phone, [$card->refresh()]);

    $html = (string) $this->get('/product/'.$phone->slug)->getContent();

    expect($html)->toContain('от '.Money::format(300000), 'от '.Money::format(240000), 'Выгода: от '.Money::format(60000));
});

it('keeps the card within three queries with bundle companions, for a group with own prices and under the floor (BT-09)', function (): void {
    ['phone' => $phone, 'case' => $case, 'glass' => $glass] = phoneSet();
    bundlesOn();
    $opt = CustomerGroup::query()->where('code', 'opt')->firstOrFail();
    $all = [$opt->id, CustomerGroup::guest()->id, CustomerGroup::retail()->id];
    $bundles = [];

    foreach ([0, 1] as $k) {
        $parts = [];

        foreach (range(0, 4) as $i) {
            $part = sellable(['name' => "Часть $k $i", 'base_price' => '500.00', 'cost_price' => '100.00', 'stock_qty' => 50]);
            gpTier($part, $opt, 1, '450.00');
            $parts[] = [$part, 1];
        }

        $bundles[] = makeBundle($parts, attributes: ['name' => 'Набор '.$k, 'sku' => 'NBW'.$k]);
    }

    $small = makeBundle([[$case, 1], [$glass, 1], [sellable(['base_price' => '300.00']), 1]], attributes: ['name' => 'Набор защиты', 'sku' => 'NBZ']);
    $colour = optionWith('Цвет', ['a', 'b']);
    $variants = variantCard(['name' => 'Чехол V'], $colour);
    variantOf($variants, [$colour->values[0]], ['stock_qty' => 9, 'base_price' => '700.00']);
    variantOf($variants, [$colour->values[1]], ['stock_qty' => 9, 'base_price' => '800.00']);
    DiscountRule::query()->get()->each->delete();
    $count = function () use ($phone): int {
        $this->get('/product/'.$phone->slug);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/product/'.$phone->slug)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    foreach (['one bundle' => [$small], 'worst' => [...$bundles, $variants->refresh()]] as $name => $companions) {
        foreach ([DiscountFloor::None, DiscountFloor::Cost] as $floor) {
            foreach ([null, $opt] as $group) {
                $this->flushSession();
                nextRequest();

                if ($group !== null) {
                    gpSignInAs($this, $group);
                    nextRequest();
                }

                DiscountRule::query()->get()->each->delete();
                discountsOn($floor);
                app(DiscountRuleRepository::class)->bump();
                $plain = $count();
                togetherRule($phone, $companions, ['applies_to_discounted' => true])->groups()->sync($all);
                app(DiscountRuleRepository::class)->bump();
                $label = $name.' '.$floor->value.' '.($group->code ?? 'guest');

                expect($count() - $plain)->toBeLessThanOrEqual(3, $label)
                    ->and(substr_count((string) $this->get('/product/'.$phone->slug)->getContent(), 'data-together-offer='))->toBe(count($companions), $label);
            }
        }
    }
});

it('counts a bundle companion at the group prices of its parts as the cart does (BN-21)', function (): void {
    ['phone' => $phone, 'case' => $case, 'glass' => $glass] = phoneSet();
    bundlesOn(['bundle_counts_as_discounted' => true]);
    $opt = CustomerGroup::query()->where('code', 'opt')->firstOrFail();
    // Retail: 1 620 ₽ against parts of 1 800 ₽ — «on promotion». The group pays 1 500 ₽ for the parts: not for it.
    $bundle = makeBundle([[$case, 1], [$glass, 1]], attributes: ['name' => 'Набор F', 'sku' => 'NBF']);
    gpTier($case, $opt, 1, '1000.00');
    gpTier($glass, $opt, 1, '500.00');
    DiscountRule::query()->get()->each->delete();
    togetherRule($phone, [$bundle->refresh()])->groups()->sync([$opt->id, CustomerGroup::guest()->id]);
    app(DiscountRuleRepository::class)->bump();

    expect(cardOffer($phone, $bundle))->toBeNull();

    gpSignInAs($this, $opt);
    nextRequest();

    expect(cardOffer($phone, $bundle)['benefit'])->toBe(Money::format(32400))->and(togetherInCart($phone, $bundle))->toBe(32400);
});

it('hides the offered companion in «С этим покупают» only while a variant with the offer is chosen (BT-04)', function (): void {
    ['case' => $case] = phoneSet();
    $colour = optionWith('Цвет', ['красный', 'синий']);
    $card = variantCard([], $colour);
    $plain = variantOf($card, [$colour->values[0]], ['stock_qty' => 9, 'base_price' => '1000.00']);
    $sale = variantOf($card, [$colour->values[1]], ['stock_qty' => 9, 'base_price' => '1000.00', 'compare_at_price' => '1500.00']);
    DiscountRule::query()->get()->each->delete();
    togetherRule($card->refresh(), [$case]);
    ProductRelation::factory()->create(['product_id' => $card->id, 'related_product_id' => $case->id, 'type' => 'bought_together']);
    $html = fn (ProductVariant $variant): string => (string) $this->get('/product/'.$card->refresh()->slug.'?variant='.$variant->id)->getContent();
    $section = function (string $page): string {
        preg_match('/<section[^>]*data-related="bought-together".*?<\/section>/s', $page, $m);

        return $m[0] ?? '';
    };

    // Offered for the plain one, so hidden there; not offered for the one on sale, so shown.
    expect($section($html($plain)))->toContain('variant-changed', 'display: none')
        ->and($section($html($sale)))->toContain('variant-changed')->not->toContain('display: none');
});

it('counts «Добавить оба» apart from the plain add (BN-26, NF-145)', function (): void {
    ['phone' => $phone, 'case' => $case] = phoneSet();

    for ($i = 0; $i < 30; $i++) {
        $this->postJson('/cart/add', ['product_id' => $phone->id]);
    }

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertOk();
});
