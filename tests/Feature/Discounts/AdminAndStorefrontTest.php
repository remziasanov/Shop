<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Filament\Pages\Settings\ManageDiscountSettings;
use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use App\Filament\Resources\DiscountRules\Pages\CreateDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\EditDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\ListDiscountRules;
use App\Filament\Resources\DiscountRules\Pages\ViewDiscountRule;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\AdminAuditEntry;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderDiscount;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Discounts\DiscountRulePreview;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Users\PermissionRegistry;
use App\Settings\DiscountSettings;
use App\Settings\ReviewSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function ruleState(array $changes = []): array
{
    return array_merge([
        'name' => 'Весна', 'public_name' => 'Весенняя', 'is_active' => true, 'type' => 'percent', 'value' => '10', 'scope' => 'all',
        'group_ids' => [CustomerGroup::guest()->id, CustomerGroup::retail()->id], 'priority' => 100,
    ], $changes);
}

it('grants the manager only the view right (NF-90, DS-23)', function (): void {
    expect(PermissionRegistry::managerDefaults())->toContain('discount_rules.view')
        ->not->toContain('discount_rules.create', 'discount_rules.update', 'discount_rules.delete');

    $manager = User::factory()->manager()->create();
    $rule = discountRule();
    actingAs($manager);

    get(DiscountRuleResource::getUrl())->assertOk();
    get(DiscountRuleResource::getUrl('create'))->assertForbidden();
    get(DiscountRuleResource::getUrl('edit', ['record' => $rule]))->assertForbidden();
    get(DiscountRuleResource::getUrl('view', ['record' => $rule]))->assertOk();

    $saver = app(DiscountRuleSaver::class);
    expect(fn () => $saver->save(null, ruleState(), $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $saver->setActive($rule, false, $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $saver->archive($rule, $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $saver->delete($rule, $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => $saver->duplicate($rule, $manager))->toThrow(AuthorizationException::class);
});

it('creates and edits a rule through the form, with targets, groups and the journal (DS-02…DS-04, DS-23)', function (): void {
    actingAs(User::factory()->admin()->create());
    $product = sellable();

    Livewire::test(CreateDiscountRule::class)
        ->fillForm(['name' => '2+1', 'type' => DiscountRuleType::NthItem->value, 'buy_qty' => 2, 'nth_percent' => 100, 'scope' => PromoScope::Products->value,
            'product_ids' => [$product->id], 'group_ids' => [CustomerGroup::retail()->id], 'channels' => ['web'], 'priority' => 5, 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = DiscountRule::query()->sole();
    expect($rule->value)->toBe('100.00')->and($rule->buy_qty)->toBe(2)->and($rule->targets->pluck('target_id')->all())->toBe([$product->id])
        ->and($rule->groups->modelKeys())->toBe([CustomerGroup::retail()->id])->and($rule->channels)->toBe(['web'])
        ->and(AdminAuditEntry::query()->where('action', 'discount_rule.created')->exists())->toBeTrue();

    Livewire::test(EditDiscountRule::class, ['record' => $rule->id])
        ->assertFormSet(['nth_percent' => 100, 'buy_qty' => 2])
        ->fillForm(['type' => DiscountRuleType::Percent->value, 'value' => '15'])
        ->call('save')
        ->assertHasNoFormErrors();

    // Fields of the other type are cleared on the server.
    expect($rule->refresh()->value)->toBe('15.00')->and($rule->buy_qty)->toBeNull();

    Livewire::test(ViewDiscountRule::class, ['record' => $rule->id])->assertOk()->assertSee('Заказов со скидкой');
});

it('checks the rule on the server (DS-23)', function (): void {
    $admin = User::factory()->admin()->create();
    $saver = app(DiscountRuleSaver::class);
    $errors = function (array $state) use ($saver, $admin): array {
        try {
            $saver->save(null, $state, $admin);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    };

    expect($errors(ruleState(['value' => '101'])))->toBe(['data.value'])
        ->and($errors(ruleState(['value' => '0'])))->toBe(['data.value'])
        ->and($errors(ruleState(['starts_at' => '2026-05-02 10:00:00', 'ends_at' => '2026-05-01 10:00:00'])))->toBe(['data.ends_at'])
        ->and($errors(ruleState(['group_ids' => []])))->toBe(['data.group_ids'])
        ->and($errors(ruleState(['scope' => 'brands', 'brands' => []])))->toBe(['data.scope'])
        ->and($errors(ruleState(['type' => 'nth_item', 'buy_qty' => 100, 'nth_percent' => 101])))->toBe(['data.nth_percent', 'data.buy_qty'])
        ->and(DiscountRule::query()->count())->toBe(0);
});

it('refuses the 201st active rule (DS-13)', function (): void {
    DiscountRule::factory()->count(DiscountRuleSaver::MAX_ACTIVE)->active()->create();

    expect(fn () => app(DiscountRuleSaver::class)->save(null, ruleState(), User::factory()->admin()->create()))->toThrow(ValidationException::class);
    expect(app(DiscountRuleSaver::class)->save(null, ruleState(['is_active' => false]), User::factory()->admin()->create())->exists)->toBeTrue();
});

it('warns without stopping the save (DS-23)', function (): void {
    $admin = User::factory()->admin()->create();
    $saver = app(DiscountRuleSaver::class);
    $saver->save(null, ruleState(), $admin);
    $second = $saver->save(null, ruleState(['value' => '60', 'combines_with_promo' => true, 'group_ids' => [CustomerGroup::factory()->create()->id]]), $admin);

    expect($saver->warnings($second))->toHaveCount(4);
});

it('lists, duplicates, switches, archives and deletes; a rule in orders cannot be deleted (DS-18, DS-23)', function (): void {
    actingAs(User::factory()->admin()->create());
    $rule = discountRule(['name' => 'Первое']);
    $used = discountRule(['name' => 'Второе']);
    OrderDiscount::factory()->create(['discount_rule_id' => $used->id]);

    Livewire::test(ListDiscountRules::class)
        ->assertCanSeeTableRecords([$rule, $used])
        ->assertActionHidden(TestAction::make('delete')->table($used))
        ->callAction(TestAction::make('duplicate')->table($rule))
        ->callAction(TestAction::make('toggle')->table($rule))
        ->callAction(TestAction::make('archive')->table($used))
        ->filterTable('status', 'archived')
        ->assertCanSeeTableRecords([$used])
        ->assertCanNotSeeTableRecords([$rule]);

    expect($rule->refresh()->is_active)->toBeFalse()->and($used->refresh()->archived_at)->not->toBeNull()
        ->and(DiscountRule::query()->where('name', 'Первое (копия)')->value('is_active'))->toBeFalsy();

    Livewire::test(ListDiscountRules::class)->callAction(TestAction::make('delete')->table($rule));
    expect(DiscountRule::query()->find($rule->id))->toBeNull();
});

it('keeps the list within ten queries (NF-92)', function (): void {
    actingAs(User::factory()->admin()->create());
    foreach (range(1, 8) as $i) {
        discountRule();
    }

    DB::enableQueryLog();
    Livewire::test(ListDiscountRules::class);
    $queries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => str_contains($q, 'discount') || str_contains($q, 'customer_group'));

    expect(count($queries))->toBeLessThanOrEqual(10);
});

it('previews a sample cart with the reasons, both variants and the unsaved rule, writing nothing (DS-24)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = scenario38();
    $socks->forceFill(['cost_price' => '200.00'])->save();
    $draft = app(DiscountRuleSaver::class)->draft(ruleState(['value' => '50', 'priority' => 1, 'public_name' => 'Черновик', 'scope' => 'products', 'product_ids' => [$shirt->id]]));
    $items = [['unit' => $socks->id.':0', 'qty' => 3], ['unit' => $shirt->id.':0', 'qty' => 2]];
    $rules = DiscountRule::query()->count();

    $result = app(DiscountRulePreview::class)->run($items, CustomerGroup::guest()->id, OrderChannel::Web, now(), 'MINI5', $draft, true);

    expect($result['rows'][0]['rest'])->toBe('500'."\u{00A0}".'₽')
        ->and($result['rows'][0]['below_cost'])->toBeTrue()
        ->and(array_column($result['rules'], 'name'))->toContain('Черновик')
        ->and(collect($result['skipped'])->pluck('reason')->implode(' '))->toContain('строка занята', 'не набрана сумма')
        ->and($result['variants']['chosen'])->toBe('a')
        ->and(DiscountRule::query()->count())->toBe($rules)
        ->and(PromoCode::query()->sum('usage_count'))->toEqual(0);

    actingAs(User::factory()->admin()->create());
    Livewire::test(ListDiscountRules::class)->mountAction('preview')->assertActionMounted('preview')->assertMountedActionModalSee('Пробная корзина');
});

it('names the add button of the sample cart «Добавить товар», not Filament\'s «Добавить к …» (DS-24)', function (): void {
    actingAs(User::factory()->admin()->create());

    Livewire::test(ListDiscountRules::class)->mountAction('preview')
        ->assertMountedActionModalSee('Добавить товар')
        ->assertMountedActionModalDontSee('Добавить к');
});

it('opens the settings page with the switch and the floor (DS-01, DS-11)', function (): void {
    actingAs(User::factory()->admin()->create());

    Livewire::test(ManageDiscountSettings::class)->fillForm(['enabled' => true, 'floor' => 'cost'])->call('save')->assertHasNoFormErrors();

    expect(app(DiscountSettings::class)->enabled)->toBeTrue()->and(app(DiscountSettings::class)->floor->value)->toBe('cost');
});

it('shows at most two hint lines on the product page, none when off, without extra queries when warm (DS-16, NF-92)', function (): void {
    ['socks' => $socks] = scenario38();
    discountRule(['public_name' => 'Третья', 'priority' => 500]);

    get(route('product.show', $socks->slug))->assertOk()
        ->assertSee('data-discount-hints', false)->assertSee('2+1: каждый третий товар бесплатно')->assertSee('−10 % при заказе от')
        ->assertDontSee('Третья');

    DB::enableQueryLog();
    get(route('product.show', $socks->slug));
    expect(preg_grep('/discount_rule/', array_column(DB::getQueryLog(), 'query')))->toBe([]);

    discountsOn(enabled: false);
    get(route('product.show', $socks->slug))->assertDontSee('data-discount-hints', false);
});

it('tells the page to send the channel of the installed app only when a rule needs it (DS-17)', function (): void {
    ['socks' => $socks] = scenario38();
    $cart = cartWith($socks);

    Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertDontSee("set('channel', 'pwa')", false);
    $rule = discountRule(['channels' => ['pwa']]);
    Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertSee("set('channel', 'pwa')", false);
    // A rule for the site only matters as much: the app must not be shown its discount (DS-15).
    $rule->forceFill(['channels' => ['web']])->save();
    Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertSee("set('channel', 'pwa')", false);
    $rule->forceFill(['channels' => ['web', 'pwa']])->save();
    Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertDontSee("set('channel', 'pwa')", false);
});

it('creates the order of the installed app when the channel arrives in the same request as submit (DS-17)', function (): void {
    ['socks' => $socks] = scenario38();
    discountRule(['value' => '50.00', 'channels' => ['pwa']]);
    $form = Livewire::withCookie('cart', cartWith($socks)->token)->test(CheckoutForm::class)->assertSee("set('channel', 'pwa')", false);
    $this->travel(10)->seconds();
    resetFormGuard();

    // The page script sets the property deferred, so it travels together with the call.
    fillCheckout($form)->update(calls: [['method' => 'submit', 'params' => [], 'path' => '']], updates: ['channel' => 'pwa']);

    $order = Order::query()->sole();
    expect($order->channel)->toBe(OrderChannel::Pwa)->and($order->auto_discount)->toBe('125.00')->and($order->total)->toBe('125.00');
});

it('shows the review request checkbox only while the reminders are on and stores it (RV-27)', function (): void {
    $product = sellable();
    $cart = cartWith($product);
    Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertDontSee('Напомнить оценить покупку');

    $reviews = app(ReviewSettings::class);
    $reviews->enabled = true;
    $reviews->requests_enabled = true;
    $reviews->save();

    $form = Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)
        ->assertSee('Напомнить оценить покупку')->assertSet('reviewRequest', false);
    $this->travel(10)->seconds();
    resetFormGuard();
    fillCheckout($form)->set('reviewRequest', true)->call('submit');

    expect(Order::query()->sole()->review_request_allowed)->toBeTrue();
});

it('adds the checkbox of the order forms only where it means something (DS-19, DS-20)', function (): void {
    actingAs(User::factory()->admin()->create());
    manualOrders();

    Livewire::test(CreateOrder::class)->assertFormFieldHidden('apply_discounts', 'form');
    ['shirt' => $shirt] = scenario38();
    Livewire::test(CreateOrder::class)->assertFormFieldVisible('apply_discounts', 'form')->assertFormSet(['apply_discounts' => true]);

    $plain = editableOrder([[$shirt, 1]]);
    Livewire::test(EditOrderContents::class, ['record' => $plain->getRouteKey()])->assertFormFieldHidden('auto_discounts', 'form');

    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($shirt, 3)->create(['cart_id' => $cart->id]);
    $order = promoCheckout($cart);
    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])->assertFormFieldVisible('auto_discounts', 'form')->assertFormSet(['auto_discounts' => true]);
});

it('stores the reminder consent of a manual order only while the reminders are on, unticked by default (RV-27)', function (): void {
    actingAs(User::factory()->admin()->create());
    manualOrders();
    $product = sellable();

    Livewire::test(CreateOrder::class)->assertFormFieldHidden('review_request', 'form');
    expect(createManual(manualData([manualItem($product)], ['reviewRequest' => true]))->review_request_allowed)->toBeFalse();

    $reviews = app(ReviewSettings::class);
    $reviews->enabled = true;
    $reviews->requests_enabled = true;
    $reviews->save();

    Livewire::test(CreateOrder::class)->assertFormFieldVisible('review_request', 'form')->assertFormSet(['review_request' => false]);

    expect(createManual(manualData([manualItem($product)]))->review_request_allowed)->toBeFalse()
        ->and(createManual(manualData([manualItem($product)], ['reviewRequest' => true]))->refresh()->review_request_allowed)->toBeTrue();
});
