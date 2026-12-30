<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\CategoryAccessMode;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\ProductPriceUpdater;
use App\Support\Money;
use Livewire\Livewire;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function buyerCart(Product ...$products): Cart
{
    $cart = Cart::factory()->create();

    foreach ($products as $product) {
        CartItem::factory()->forProduct($product->refresh())->create(['cart_id' => $cart->id]);
    }

    return $cart;
}

it('prices a bundle for a group like any product: tier, exact price (BN-19)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $group = CustomerGroup::factory()->create();
    gpTier($bundle, $group, 1, '2000.00');
    gpTier($bundle, $group, 2, '1800.00');
    $resolver = app(PriceResolver::class);

    expect($resolver->resolve($bundle->refresh(), $group, 1)->unitPrice)->toBe(200000)
        ->and($resolver->resolve($bundle, $group, 2)->unitPrice)->toBe(180000)
        ->and($resolver->resolve($bundle, CustomerGroup::guest(), 2)->unitPrice)->toBe(247500);
});

it('skips a vanished bundle when an order is repeated and adds none of its parts (BN-29)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(buyerCart($bundle, $spoon), checkoutData());
    $bundle->refresh()->delete();
    $cart = Cart::factory()->create();

    $report = app(CartService::class)->addFromOrder($cart, $order->fresh());

    expect($report->added)->toBe(1)
        ->and($report->skipped)->toBe(['Набор для кофе'])
        ->and(CartItem::query()->where('cart_id', $cart->id)->pluck('product_id')->all())->toBe([$spoon->id]);
});

it('tells only the name and quantity of a component closed to the viewer (BN-08, NF-143)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $page = fn (): string => (string) $this->get('/product/'.$bundle->refresh()->slug)->assertOk()->getContent();
    expect($page())->toContain(Money::format(129000));

    $turka->update(['is_active' => false]);
    $html = $page();
    $block = substr($html, (int) strpos($html, 'data-bundle-parts'));
    $first = substr($block, (int) strpos($block, 'data-bundle-part>'), 900);

    expect($first)->toContain('Турка', '× 1')->not->toContain(Money::format(129000), '<img', '<a ');
});

it('recalculates a code around a bundle line and keeps it off the discounted bundle (BN-21, BN-41)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    PromoCode::factory()->create(['code' => 'SALE5', 'value' => '5', 'applies_to_discounted' => false]);
    $cart = buyerCart($bundle, $spoon);
    $cart->forceFill(['promo_code' => 'SALE5'])->save();
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    $admin = User::factory()->admin()->create();
    $line = $order->items->firstWhere('is_bundle', true);
    $plain = $order->items->firstWhere('is_bundle', false);
    $data = EditData::fromOrder($order->load('items'));

    app(OrderEditor::class)->apply($order->id, (int) $order->version, $data->with(['items' => [EditItem::fromItem($line), EditItem::fromItem($plain, 3)]]), $admin);

    expect($line->refresh()->promo_discount)->toBe('0.00')
        ->and($plain->refresh()->promo_discount)->toBe('27.00')
        ->and($order->refresh()->promo_discount)->toBe('27.00');
});

it('explains the price of a bundle by its composition (BN-19)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $lines = fn (Product $product): array => app(ProductPriceUpdater::class)->explain($product->refresh())->explanation->toLines();

    expect($lines($bundle))->toBe([__('pricing.explanation.bundle', ['sum' => Money::format(275000), 'discount' => Money::format(27500), 'price' => Money::format(247500)])])
        ->and($lines(makeBundle([[$spoon, 6]], BundlePriceMode::Fixed, null, ['base_price' => '900.00'])))->toBe([__('pricing.explanation.bundle_own', ['sum' => Money::format(108000), 'discount' => Money::format(18000), 'price' => Money::format(90000)])]);
});

it('asks before a component is switched off (BN-07)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $this->actingAs(User::factory()->admin()->create());

    // The form stops and asks; nothing is saved until the answer.
    $page = Livewire::test(EditProduct::class, ['record' => $spoon->id])
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertActionMounted('confirmDeactivation');
    expect($spoon->refresh()->is_active)->toBeTrue();

    $page->callMountedAction()->assertHasNoFormErrors();
    expect($spoon->refresh()->is_active)->toBeFalse()->and($bundle->refresh()->bundle_issue)->not->toBeNull();

    // The inline switch of the list cannot ask, so it leaves a component on.
    $spoon->update(['is_active' => true]);
    Livewire::test(ListProducts::class)->call('updateTableColumnState', 'is_active', (string) $spoon->id, false);
    expect($spoon->refresh()->is_active)->toBeTrue();
});

it('tells no sum, benefit or struck price while a component is closed to the group (N2, NF-143)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $sum = Money::format(275000);
    $product = fn (): string => (string) $this->get('/product/'.$bundle->refresh()->slug)->assertOk()->getContent();
    $list = fn (): string => (string) $this->get('/catalog')->assertOk()->getContent();

    expect($product())->toContain($sum, 'data-bundle-benefit')->and($list())->toContain($sum);

    configureGuest([], CategoryAccessMode::AllExcept, [$turka->category]);
    $html = $product();

    expect($html)->toContain('data-bundle-parts', 'Турка', Money::format(64000))
        ->not->toContain($sum, 'data-bundle-benefit', 'data-bundle-separately', Money::format(129000))
        ->and($list())->toContain('Набор для кофе')->not->toContain($sum);
});

it('names the bundles in the bulk deactivation question and reads nothing with bundles off (N5)', function (): void {
    ['spoon' => $spoon] = coffeeSet();
    $this->actingAs(User::factory()->admin()->create());
    $warning = __('bundles.admin.used_in_confirm', ['bundles' => 'Набор для кофе (NABOR-KOFE)']);

    $question = fn (): string => (string) Livewire::test(ListProducts::class)
        ->mountTableBulkAction('deactivate', [$spoon->id])
        ->instance()->getMountedAction()?->getModalDescription();

    expect($question())->toBe($warning);

    bundlesOn(['bundles_enabled' => false]);

    expect($question())->toBe(__('filament-actions::modal.confirmation'));
});

it('strikes no sum in the list while a component is in a category switched off for everyone (NF-143)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $sum = Money::format(275000);
    $list = fn (): string => (string) $this->get('/catalog')->assertOk()->getContent();

    expect($list())->toContain($sum);
    $turka->category->update(['is_active' => false]);

    expect($list())->toContain('Набор для кофе')->not->toContain($sum);
});
