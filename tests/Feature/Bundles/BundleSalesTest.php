<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SalesMode;
use App\Enums\StockMovementReason;
use App\Exceptions\CartChangedException;
use App\Exceptions\ReturnException;
use App\Exceptions\SalesException;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Bundles\BundleEditor;
use App\Services\Cart\CartService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\InquiryData;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Returns\ReturnService;
use App\Services\Stock\StockMovementQuery;
use Livewire\Livewire;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** @param  list<array{Product, int}>  $lines */
function bundleCart(array $lines): Cart
{
    $cart = Cart::factory()->create();

    foreach ($lines as [$product, $qty]) {
        CartItem::factory()->forProduct($product->refresh(), $qty)->create(['cart_id' => $cart->id]);
    }

    return $cart;
}

function stockOf(Product ...$products): array
{
    return array_map(fn (Product $p): int => (int) $p->refresh()->stock_qty, $products);
}

it('warns about a unit that is in the cart alone and in a bundle (BN-28, scenario 47)', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee] = coffeeSet();
    $cart = bundleCart([[$bundle, 2], [$coffee, 4]]);
    $summary = app(CartService::class)->summary($cart);

    expect($summary->demandShortage)->toBeTrue()
        ->and($summary->canProceed())->toBeFalse()
        ->and($summary->lines[0]->issue)->toBeNull()
        ->and($summary->lines[0]->bundle?->text())->toBe('Турка × 1, Кофе 250 г × 2, Ложка × 1')
        ->and($summary->lines[1]->maxQty)->toBe(3)
        ->and($summary->lines[1]->issue)->toBe(__('bundles.cart.shared_shortage', ['name' => 'Кофе 250 г']));

    CartItem::query()->where('cart_id', $cart->id)->where('product_id', $coffee->id)->update(['qty' => 2]);

    expect(app(CartService::class)->summary($cart)->demandShortage)->toBeFalse();
});

it('limits a cart row to what can be assembled (BN-27)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $cart = Cart::factory()->create();
    $item = app(CartService::class)->add($cart, $bundle->refresh(), 10);

    expect($item->qty)->toBe(3);
});

it('takes a code only on the other rows when a bundle counts as discounted (BN-21)', function (bool $counts, int $discount): void {
    ['bundle' => $bundle, 'coffee' => $coffee] = coffeeSet();
    bundlesOn(['bundle_counts_as_discounted' => $counts]);
    PromoCode::factory()->create(['code' => 'SALE5', 'value' => '5', 'applies_to_discounted' => false]);
    $cart = bundleCart([[$bundle, 1], [$coffee, 1]]);
    $cart->forceFill(['promo_code' => 'SALE5'])->save();

    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    // 5 % of the coffee, or of the coffee and the bundle.
    expect((string) $order->promo_discount)->toBe(number_format($discount / 100, 2, '.', ''));
})->with([[true, 3200], [false, 15575]]);

it('stores one line with a snapshot and takes the components from stock (BN-32…BN-36)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCart([[$bundle, 2], [$coffee, 2]]), checkoutData());
    $line = $order->items->firstWhere('is_bundle', true);
    $parts = OrderItemComponent::query()->where('order_item_id', $line->id)->orderBy('position')->get();

    expect($order->items)->toHaveCount(2)
        ->and($line->total)->toBe('4950.00')
        ->and($line->cost_price)->toBe('1540.00')
        ->and($line->stock_applied_qty)->toBe(2)
        ->and($parts->pluck('amount')->all())->toBe(['2322.00', '2304.00', '324.00'])
        ->and($parts->pluck('qty')->all())->toBe([2, 4, 2])
        ->and($parts->pluck('stock_applied_qty')->all())->toBe([2, 4, 2])
        ->and(stockOf($turka, $coffee, $spoon))->toBe([3, 1, 18])
        ->and($bundle->refresh()->stock_qty)->toBe(0);

    $row = StockMovement::query()->where('product_id', $coffee->id)->where('reason', StockMovementReason::OrderCreated->value)->sole();

    expect($row->stock_delta)->toBe(-6)->and((int) $row->bundle_qty)->toBe(4)->and($row->bundle_skus)->toBe('NABOR-KOFE')
        ->and(StockMovement::query()->where('product_id', $turka->id)->latest('id')->first()?->bundle_qty)->toBe(2)
        ->and(StockMovement::query()->where('product_id', $bundle->id)->count())->toBe(0);

    // The composition changes in the catalog: the order keeps its own.
    app(BundleEditor::class)->save($bundle->refresh(), [['unit' => 'p:'.$spoon->id, 'qty' => 5]], BundlePriceMode::Percent, '0');

    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled);

    expect(stockOf($turka, $coffee, $spoon))->toBe([5, 7, 20])
        ->and($line->refresh()->stock_applied_qty)->toBe(0)
        ->and(OrderItemComponent::query()->where('order_item_id', $line->id)->sum('stock_applied_qty'))->toEqual(0)
        ->and(StockMovement::query()->where('product_id', $coffee->id)->latest('id')->first()?->bundle_qty)->toBe(4);
});

it('holds, completes and releases a reservation of a bundle (BN-15, BN-35)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee] = coffeeSet();
    $service = app(OrderService::class);

    $reservation = $service->createReservation($bundle->refresh(), reservationData(2));

    expect($coffee->refresh()->reserved_qty)->toBe(4)
        ->and($reservation->items->first()->is_bundle)->toBeTrue()
        ->and($bundle->refresh()->stock_qty)->toBe(1);

    $service->changeStatus($reservation, OrderStatus::Reserved);
    $service->changeStatus($reservation, OrderStatus::Completed);

    expect(stockOf($turka, $coffee))->toBe([3, 3])->and($coffee->refresh()->reserved_qty)->toBe(0);

    $second = $service->createReservation($bundle->refresh(), reservationData(1));
    $service->delete($second);

    expect($coffee->refresh()->reserved_qty)->toBe(0)->and($coffee->stock_qty)->toBe(3);
});

it('refuses the whole order when a component is short (BN-35)', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee, 'turka' => $turka] = coffeeSet();
    $cart = bundleCart([[$bundle, 2], [$coffee, 4]]);

    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(CartChangedException::class)
        ->and(Order::query()->count())->toBe(0)
        ->and(stockOf($turka, $coffee))->toBe([5, 7]);
});

it('takes what there is of each component with «под заказ» on (BN-15)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee] = coffeeSet();
    sales(['allow_backorder' => true]);

    $order = app(OrderService::class)->createFromCart(bundleCart([[$bundle, 5]]), checkoutData());
    $line = $order->items->first();

    expect(stockOf($turka, $coffee))->toBe([0, 0])
        ->and(OrderItemComponent::query()->orderBy('position')->pluck('stock_applied_qty')->all())->toBe([5, 7, 5])
        ->and($line->refresh()->stock_applied_qty)->toBe(3);
});

it('does not create an order from a composition the page did not show (BN-34)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'spoon' => $spoon] = coffeeSet();
    $cart = bundleCart([[$bundle, 1]]);
    $form = fillCheckout(livewireWithCart(CheckoutForm::class, $cart));

    app(BundleEditor::class)->save($bundle->refresh(), [['unit' => 'p:'.$turka->id, 'qty' => 1], ['unit' => 'p:'.$spoon->id, 'qty' => 1]], BundlePriceMode::Fixed, null);

    $this->travel(1)->minutes();
    $form->call('submit')->assertRedirect(route('cart'));
    expect(Order::query()->count())->toBe(0);
    resetFormGuard();

    $again = fillCheckout(livewireWithCart(CheckoutForm::class, $cart));
    $this->travel(1)->minutes();
    $again->call('submit');

    expect(OrderItemComponent::query()->count())->toBe(2);
});

it('creates an inquiry about a bundle without a snapshot or stock (BN-15)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $bundle->refresh()->update(['sales_mode' => SalesMode::Inquiry]);

    $order = app(OrderService::class)->createInquiry($bundle, new InquiryData(1, 'Иван', '+7 900 123-45-67', null, null, true, '127.0.0.1', 'Pest'));

    expect($order->type)->toBe(OrderType::Inquiry)
        ->and($order->items->first()->is_bundle)->toBeFalse()
        ->and(OrderItemComponent::query()->count())->toBe(0)
        ->and($turka->refresh()->stock_qty)->toBe(5);
});

it('keeps the order editor and returns away from bundle lines', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCart([[$bundle, 1], [$spoon, 1]]), checkoutData());
    returnsOn();
    $admin = returnAdmin();
    $line = $order->items->firstWhere('is_bundle', true);
    $plain = $order->items->firstWhere('is_bundle', false);
    $editor = app(OrderEditor::class);
    $apply = fn (array $items) => $editor->apply($order->id, (int) $order->refresh()->version, EditData::fromOrder($order->load('items'))->with(['items' => $items]), $admin);

    expect(fn () => $apply([EditItem::fromItem($line, 2), EditItem::fromItem($plain)]))->toThrow(SalesException::class, __('bundles.errors.editor'))
        ->and(fn () => $apply([EditItem::fromItem($plain)]))->toThrow(SalesException::class, __('bundles.errors.editor'))
        ->and(fn () => $apply([EditItem::fromItem($line), EditItem::fromItem($plain), new EditItem(null, $bundle->id, null, 1)]))->toThrow(SalesException::class);

    // Another position of the same order can still be edited; the bundle line stays as it was.
    $apply([EditItem::fromItem($line), EditItem::fromItem($plain, 3)]);

    expect($line->refresh()->stock_applied_qty)->toBe(1)
        ->and($spoon->refresh()->stock_qty)->toBe(20 - 1 - 3)
        ->and(OrderItemComponent::query()->count())->toBe(3);

    app(OrderService::class)->changeStatus($order->refresh(), OrderStatus::Confirmed);
    app(OrderService::class)->changeStatus($order, OrderStatus::Ready);
    app(OrderService::class)->changeStatus($order, OrderStatus::Completed);

    expect(fn () => app(ReturnService::class)->create($order->id, ['reason' => 'defect', 'lines' => [['order_item_id' => $line->id, 'qty' => 1, 'disposition' => 'restock']]], $admin))
        ->toThrow(ReturnException::class, __('returns.errors.bundle', ['name' => 'Набор для кофе']));
});

it('keeps an existing order working with bundles switched off (BN-01)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(bundleCart([[$bundle, 1]]), checkoutData());
    bundlesOn(['bundles_enabled' => false]);

    $this->get('/product/'.$bundle->refresh()->slug)->assertNotFound();
    $summary = app(CartService::class)->summary(bundleCart([[$bundle, 1]]));
    expect($summary->lines[0]->unavailable)->toBeTrue()
        ->and(Product::query()->active()->whereKey($bundle->id)->exists())->toBeFalse();

    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled);

    expect($turka->refresh()->stock_qty)->toBe(5);
});

it('shows the composition in the cart, the mails and the documents (BN-37)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $cart = bundleCart([[$bundle, 2]]);

    livewireWithCart(CartPage::class, $cart)->assertSee('Турка × 1, Кофе 250 г × 2, Ложка × 1');

    $order = app(OrderService::class)->createFromCart($cart, checkoutData())->fresh('items');
    $line = $order->items->first();

    expect($order->partLines($line))->toBe(['Турка × 2', 'Кофе 250 г × 4', 'Ложка × 2']);

    $mail = view('mail.partials.items', ['order' => $order])->render();
    expect($mail)->toContain('Кофе 250 г');
    $this->get(route('order.thanks', $order->uuid))->assertOk()->assertSee('Кофе 250 г × 4');
});

it('marks journal movements made in bundles and filters them (BN-36)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    app(OrderService::class)->createFromCart(bundleCart([[$bundle, 1], [$spoon, 1]]), checkoutData());
    warehouse(['journal_enabled' => true]);
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ListStockMovements::class)
        ->assertSee(__('bundles.journal.in_bundle', ['qty' => 1, 'skus' => 'NABOR-KOFE']));

    $rows = StockMovementQuery::apply(StockMovement::query(), ['bundle' => 'yes'])->get();

    // The spoon has one row for both: two pieces left, one of them in the set.
    expect($rows)->toHaveCount(3)
        ->and($rows->firstWhere('product_id', $spoon->id)->stock_delta)->toBe(-2)
        ->and((int) $rows->firstWhere('product_id', $spoon->id)->bundle_qty)->toBe(1);
});
