<?php

declare(strict_types=1);

use App\Enums\DiscountRuleType;
use App\Enums\DiscountTargetRole;
use App\Enums\OrderChannel;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\DiscountRules\Pages\CreateDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\ListDiscountRules;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\ProductRelation;
use App\Models\User;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartService;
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
        app(DiscountRuleRepository::class)->bump();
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
