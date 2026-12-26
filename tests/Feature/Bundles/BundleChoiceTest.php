<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\BundleChoiceBase;
use App\Enums\BundleChoiceMode;
use App\Enums\BundleIssue;
use App\Enums\BundlePriceMode;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SalesMode;
use App\Enums\StockMovementReason;
use App\Exceptions\BundleException;
use App\Exceptions\CartChangedException;
use App\Exceptions\SalesException;
use App\Exceptions\VariantException;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Livewire\Storefront\AddToCart;
use App\Livewire\Storefront\BundleAddToCart;
use App\Livewire\Storefront\BundleInquiryForm;
use App\Livewire\Storefront\CartPage;
use App\Models\AdminAuditEntry;
use App\Models\BundleItem;
use App\Models\BundleItemVariant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleDoctor;
use App\Services\Bundles\BundleEditor;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleLoader;
use App\Services\Bundles\BundlePricer;
use App\Services\Cart\CartMerger;
use App\Services\Cart\CartService;
use App\Services\Catalog\ProductDuplicator;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockService;
use App\Services\Variants\VariantService;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
 * BN-56…BN-69, NF-159…NF-162 (version 3.6.1): the buyer's choice of a variant inside a bundle.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('keeps the choice switched off after an update until the administrator turns it on (BN-56, NF-159)', function (): void {
    $settings = app(CatalogSettings::class);

    expect($settings->bundle_choice_enabled)->toBeFalse()
        ->and($settings->bundle_choice_price_base)->toBe(BundleChoiceBase::Min->value)
        ->and($settings->bundle_choice_preselect)->toBeFalse()
        ->and([$settings->bundle_choice_max_rows, $settings->bundle_choice_max_variants])->toBe([3, 30])
        ->and(BundleFeatures::choiceSwitchAvailable())->toBeTrue();

    bundlesOn();
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ManageCatalogSettings::class)
        ->assertFormFieldIsEnabled('bundle_choice_enabled')
        ->set('data.bundle_choice_enabled', true)
        ->set('data.bundle_choice_price_base', 'max')
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = app(CatalogSettings::class)->refresh();
    expect($settings->bundle_choice_enabled)->toBeTrue()->and($settings->bundle_choice_price_base)->toBe('max');
});

it('refuses a choosable row and sells no existing one while the choice is off, whatever the cache says (BN-56, BN-59)', function (): void {
    ['bundle' => $bundle, 'scarf' => $scarf, 'shirt' => $shirt, 'm' => $m] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    $order = app(OrderService::class)->createFromCart(choiceCart($bundle, [$shirt->id => $m->id]), checkoutData());

    bundlesOn(['bundle_choice_enabled' => false]);

    // The cache still says «fine»: the sale is decided by the switch.
    expect($bundle->refresh()->bundle_issue)->toBeNull();
    expect(fn () => app(CartService::class)->add($cart, $bundle, 1, null, [$shirt->id => $m->id]))->toThrow(SalesException::class);
    expect(fn () => app(OrderService::class)->createReservation($bundle, reservationData(1), null, [$shirt->id => $m->id]))->toThrow(SalesException::class);
    expect(fn () => app(OrderService::class)->createInquiry($bundle, inquiryData(), null, [$shirt->id => $m->id]))->toThrow(SalesException::class);
    $line = app(CartService::class)->summary($cart)->lines[0];
    expect($line->unavailable)->toBeTrue()->and($line->chooseAgain)->toBeFalse()->and($line->issue)->toBe(__('bundles.cart.unavailable'));
    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(1);
    expect(fn () => app(BundleEditor::class)->save($bundle, [['unit' => 'c:'.$shirt->id, 'qty' => 2]], $bundle->bundle_price_mode, '10'))
        ->toThrow(BundleException::class, __('bundles.errors.choice_off'));

    // The order placed before keeps working: cancelling returns the size to its own stock.
    expect($m->refresh()->stock_qty)->toBe(1);
    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, User::factory()->admin()->create());
    expect($m->refresh()->stock_qty)->toBe(2)->and($scarf->refresh()->stock_qty)->toBe(20);
});

it('stores the rows, the list and the new unique cart line, none of them mass assignable (BN-57, NF-162)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    app(BundleEditor::class)->save($bundle, [['unit' => 'c:'.$shirt->id, 'qty' => 2, 'choice' => 'list', 'variants' => [$l->id, $m->id]]], $bundle->bundle_price_mode, '10');
    $row = BundleItem::query()->where('bundle_id', $bundle->id)->sole();

    expect($row->choice)->toBe(BundleChoiceMode::List)->and($row->variant_id)->toBeNull()->and($row->variant_key)->toBe(0)
        ->and(BundleItemVariant::query()->pluck('variant_id')->sort()->values()->all())->toBe([$m->id, $l->id])
        ->and($bundle->refresh()->bundle_has_choice)->toBeTrue()
        ->and($bundle->isFillable('bundle_has_choice'))->toBeFalse()
        ->and((new CartItem)->isFillable('bundle_choice'))->toBeFalse()
        ->and((new OrderItem)->isFillable('bundle_choice'))->toBeFalse()
        ->and(Schema::hasColumns('order_items', ['bundle_choice']))->toBeTrue()
        ->and(collect(Schema::getIndexes('cart_items'))->pluck('name'))->toContain('cart_items_line_unique');

    // A factory row of each kind.
    BundleItemVariant::factory()->create(['variant_id' => $m->id]);
    expect(BundleItem::factory()->choice($shirt)->create()->choice)->toBe(BundleChoiceMode::Any);
});

it('checks a choosable row in the editor (BN-58)', function (): void {
    ['bundle' => $bundle, 'scarf' => $scarf, 'shirt' => $shirt, 's' => $s, 'm' => $m] = choiceSet();
    $save = fn (array $rows) => app(BundleEditor::class)->save($bundle->refresh(), $rows, BundlePriceMode::Percent, '10');
    $choice = ['unit' => 'c:'.$shirt->id, 'qty' => 1];
    $plainCard = variantCard(['sku' => 'OTHER'], optionWith('Цвет', ['красный']));

    expect(fn () => $save([$choice, $choice]))->toThrow(BundleException::class, __('bundles.errors.duplicate'))
        ->and(fn () => $save([$choice, ['unit' => 'v:'.$m->id, 'qty' => 1]]))->toThrow(BundleException::class, __('bundles.errors.duplicate'))
        ->and(fn () => $save([['unit' => 'c:'.$scarf->id, 'qty' => 2]]))->toThrow(BundleException::class, 'нет модификаций')
        ->and(fn () => $save([['unit' => 'c:'.$plainCard->id, 'qty' => 2]]))->toThrow(BundleException::class, 'ни одной активной')
        ->and(fn () => $save([[...$choice, 'qty' => 2, 'choice' => 'list', 'variants' => [$m->id]]]))->toThrow(BundleException::class, __('bundles.errors.choice_list_min'))
        ->and(fn () => $save([[...$choice, 'qty' => 2, 'choice' => 'list', 'variants' => [$m->id, 999999]]]))->toThrow(BundleException::class, __('bundles.errors.choice_foreign'));

    choiceOn(['bundle_choice_max_variants' => 2]);
    expect(fn () => $save([[...$choice, 'qty' => 2]]))->toThrow(BundleException::class, 'больше 2');
    choiceOn(['bundle_choice_max_variants' => 30, 'bundle_choice_max_rows' => 1]);
    $cap = variantCard(['sku' => 'CAP'], $colour = optionWith('Цвет кепки', ['синий']));
    variantOf($cap, [$colour->values[0]], ['stock_qty' => 3]);
    expect(fn () => $save([$choice, ['unit' => 'c:'.$cap->id, 'qty' => 1]]))->toThrow(BundleException::class, 'не больше 1');

    $shirt->forceFill(['price_on_request' => true])->saveQuietly();
    expect(fn () => $save([[...$choice, 'qty' => 2]]))->toThrow(BundleException::class, 'Цена по запросу');
});

it('stops a bundle only when a choosable row has nothing left to choose (BN-59)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet();
    $variants = app(VariantService::class);

    $variants->update($s, ['is_active' => false]);
    $variants->update($m, ['is_active' => false]);
    expect($bundle->refresh()->bundle_issue)->toBeNull();
    $variants->update($l, ['is_active' => false]);
    expect($bundle->refresh()->bundle_issue)->toBe(BundleIssue::ChoiceEmpty)->and($bundle->stock_qty)->toBe(0);

    $shirt->refresh()->update(['is_active' => false]);
    expect($bundle->refresh()->bundle_issue)->toBe(BundleIssue::ComponentInactive);
    $shirt->update(['is_active' => true]);

    bundlesOn(['bundle_choice_enabled' => false]);
    app(BundleAggregator::class)->refreshChoices();
    expect($bundle->refresh()->bundle_issue)->toBe(BundleIssue::ChoiceOff);

    // Variants cannot be switched off altogether while a row lets the buyer choose.
    choiceOn();
    expect(fn () => app(VariantService::class)->disable($shirt->refresh()))->toThrow(VariantException::class, 'Набор болельщика');
});

it('counts the sum over the allowed variants and sells what the chosen one has (BN-60)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l, 'scarf' => $scarf] = choiceSet();

    expect($bundle->stock_qty)->toBe(7);
    app(StockService::class)->setStock($scarf, 4);
    expect($bundle->refresh()->stock_qty)->toBe(4);
    app(StockService::class)->setStock($scarf->refresh(), 20);

    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    $item = app(CartService::class)->add($cart, $bundle->refresh(), 5, null, [$shirt->id => $m->id]);
    expect($item->qty)->toBe(2);
    expect(fn () => app(CartService::class)->add($cart, $bundle->refresh(), 1, null, [$shirt->id => $s->id]))->toThrow(SalesException::class);

    // A variant without stock tracking lifts the limit of its row: the scarf limits the card then.
    app(StockService::class)->setStock($l, null);
    expect($bundle->refresh()->stock_qty)->toBe(20);
});

it('prices the bundle by the base variant of the setting and follows its changes (BN-61)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet([1, 2, 5]);
    expect($bundle->final_price)->toBe('2700.00')->and($bundle->bundle_parts_price)->toBe('3000.00');

    app(VariantService::class)->update($l, ['base_price' => '2000.00']);
    expect($bundle->refresh()->final_price)->toBe('2700.00');

    choiceOn(['bundle_choice_price_base' => 'max']);
    app(BundleAggregator::class)->refreshChoices();
    expect($bundle->refresh()->final_price)->toBe('3150.00')->and($bundle->bundle_parts_price)->toBe('3500.00');

    // The price does not depend on the choice; the «discounted» sum of a line is that of the chosen variant.
    $lines = app(CartService::class)->summary(choiceCart($bundle, [$shirt->id => $s->id], [$shirt->id => $l->id]))->lines;
    expect([$lines[0]->currentPrice, $lines[1]->currentPrice])->toBe([315000, 315000])
        ->and([$lines[0]->bundle->sum, $lines[1]->bundle->sum])->toBe([300000, 350000]);
});

it('shows the sizes on the card, the empty one disabled, and asks to choose (BN-62, BN-63)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet();

    $page = (string) $this->get('/product/'.$bundle->slug)->assertOk()->getContent();
    expect($page)->toContain('data-bundle-choice="'.$shirt->id.'"', __('bundles.choice.choose', ['name' => 'Размер']), 'Размер: M', __('bundles.choice.out'), 'storefront.bundle-add-to-cart', 'data-choice-summary', 'data-bundle-name="Футболка"')
        ->and($page)->toMatch('/value="'.$s->id.'"[^>]*disabled/')
        ->and($page)->not->toMatch('/value="'.$m->id.'"[^>]*checked/')
        ->and($page)->not->toContain('Осталось');

    choiceOn(['bundle_choice_preselect' => true]);
    expect((string) $this->get('/product/'.$bundle->slug)->getContent())->toMatch('/value="'.$m->id.'"[^>]*checked/');

    Livewire::test(BundleAddToCart::class, ['productId' => $bundle->id])
        ->call('add')
        ->assertSee(__('bundles.choice.required', ['name' => 'Футболка']))
        ->assertDispatched('bundle-choice-focus', id: $shirt->id);
    Livewire::test(BundleAddToCart::class, ['productId' => $bundle->id])
        ->set('choice', [$shirt->id => $m->id])
        ->call('add')
        ->assertDispatched('cart-updated');
    expect(CartItem::query()->sole()->bundle_choice)->toBe($shirt->id.':'.$m->id);

    // A forged choice from the browser only fails.
    Livewire::test(BundleAddToCart::class, ['productId' => $bundle->id])->set('choice', [$shirt->id => 'x'])->call('add')->assertNotDispatched('cart-updated');
    // The ordinary component takes none.
    Livewire::test(AddToCart::class, ['productId' => $bundle->id])->call('add')->assertNotDispatched('cart-updated');
    expect(CartItem::query()->count())->toBe(1);
});

it('links to the page from a list instead of adding to the cart (BN-63)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m] = choiceSet();

    $list = (string) $this->get('/catalog')->assertOk()->getContent();
    expect($list)->toContain('data-action="select"')->toContain(__('variant_storefront.choose'));

    $this->postJson('/cart/add', ['product_id' => $bundle->id])->assertStatus(422)->assertJsonPath('url', route('product.show', $bundle->slug));
    $this->postJson('/cart/add', ['product_id' => $bundle->id, 'choice' => [$shirt->id => 'M']])->assertStatus(422);
    $this->postJson('/cart/add', ['product_id' => $bundle->id, 'choice' => [$shirt->id => $m->id]])->assertOk();
    expect(CartItem::query()->sole()->bundle_choice)->toBe($shirt->id.':'.$m->id);
});

it('keeps one line per choice and refuses anything the composition does not allow (BN-64, NF-161)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l, 'scarf' => $scarf] = choiceSet([5, 5, 5]);
    $other = variantOf(variantCard(['sku' => 'CAP'], $colour = optionWith('Цвет', ['синий'])), [$colour->values[0]], ['stock_qty' => 3]);
    $cart = choiceCart($bundle, [$shirt->id => $m->id], [$shirt->id => $l->id], [$shirt->id => $m->id]);

    expect($cart->items()->orderBy('id')->pluck('qty', 'bundle_choice')->all())->toBe([$shirt->id.':'.$m->id => 2, $shirt->id.':'.$l->id => 1]);

    $add = fn (array $choice) => app(CartService::class)->add($cart, $bundle->refresh(), 1, null, $choice);
    expect(fn () => $add([]))->toThrow(SalesException::class)
        ->and(fn () => $add([$shirt->id => $other->id]))->toThrow(SalesException::class)
        ->and(fn () => $add([$shirt->id => $m->id, $scarf->id => $m->id]))->toThrow(SalesException::class)
        ->and(fn () => $add([$other->product_id => $other->id]))->toThrow(SalesException::class);
    app(VariantService::class)->update($s, ['is_active' => false]);
    expect(fn () => $add([$shirt->id => $s->id]))->toThrow(SalesException::class);
    expect(fn () => app(CartService::class)->add($cart, $scarf, 1, null, [$shirt->id => $m->id]))->toThrow(SalesException::class);

    $lines = app(CartService::class)->summary($cart)->lines;
    expect($lines[0]->bundle->text())->toBe('Шарф × 1, Футболка (Размер: M) × 1')
        ->and(app(CartService::class)->count($cart))->toBe(3);

    // The list no longer allows L: the line is unavailable and leads back to the page.
    app(BundleEditor::class)->save($bundle->refresh(), [['unit' => 'p:'.$scarf->id, 'qty' => 1], ['unit' => 'c:'.$shirt->id, 'qty' => 1, 'choice' => 'list', 'variants' => [$m->id, $s->id]]], $bundle->bundle_price_mode, '10');
    $lines = app(CartService::class)->summary($cart)->lines;
    expect($lines[0]->unavailable)->toBeFalse()->and($lines[1]->unavailable)->toBeTrue()->and($lines[1]->chooseAgain)->toBeTrue()
        ->and($lines[1]->issue)->toBe(__('bundles.choice.unavailable'));
});

it('shares the demand of a variant between lines and changes a line by its id (BN-64)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id], [$shirt->id => $l->id]);
    app(CartService::class)->add($cart, $shirt, 2, $m->id);
    $summary = app(CartService::class)->summary($cart);

    expect($summary->demandShortage)->toBeTrue()->and($summary->lines[2]->maxQty)->toBe(1);

    [$first, $second] = [$summary->lines[0]->item->id, $summary->lines[1]->item->id];
    $page = livewireWithCart(CartPage::class, $cart);
    $page->assertSee('data-cart-line', false)->assertSee('removeLine('.$first.')', false)
        ->set('qtys.i'.$second, 3);
    expect(CartItem::query()->find($second)->qty)->toBe(3)->and(CartItem::query()->find($first)->qty)->toBe(1);

    $page->call('removeLine', $first);
    expect(CartItem::query()->whereKey($first)->exists())->toBeFalse()->and(CartItem::query()->whereKey($second)->exists())->toBeTrue();

    // Only a line of the visitor's own cart.
    $foreign = choiceCart($bundle, [$shirt->id => $l->id])->items()->sole();
    $page->call('removeLine', $foreign->id);
    expect(CartItem::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('merges carts by product and choice on sign-in (BN-64)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet([0, 5, 5]);
    $customer = Customer::factory()->create();
    $own = choiceCart($bundle, [$shirt->id => $m->id]);
    $own->forceFill(['customer_id' => $customer->id])->save();
    $guest = choiceCart($bundle, [$shirt->id => $m->id], [$shirt->id => $l->id]);

    app(CartMerger::class)->merge($customer, $guest->token);

    expect($own->items()->orderBy('id')->pluck('qty', 'bundle_choice')->all())->toBe([$shirt->id.':'.$m->id => 2, $shirt->id.':'.$l->id => 1]);
});

it('sells the chosen variants at checkout with a snapshot, the journal and the choice kept (BN-65, BN-66)', function (): void {
    ['bundle' => $bundle, 'scarf' => $scarf, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id], [$shirt->id => $l->id]);
    app(CartService::class)->add($cart, $bundle->refresh(), 1, null, [$shirt->id => $m->id]);

    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    $items = $order->items()->with('components')->orderBy('id')->get();

    expect($items)->toHaveCount(2)
        ->and($items->pluck('bundle_choice')->all())->toBe([$shirt->id.':'.$m->id, $shirt->id.':'.$l->id])
        ->and($items[0]->components->pluck('variant_id')->all())->toBe([null, $m->id])
        ->and($items[0]->components[1]->variant_label)->toBe('Размер: M')
        ->and($items[0]->components[1]->sku)->toBe('SHIRT-M')
        ->and([$m->refresh()->stock_qty, $l->refresh()->stock_qty, $scarf->refresh()->stock_qty])->toBe([0, 4, 17])
        ->and($bundle->refresh()->stock_qty)->toBe(4)
        ->and(StockMovement::query()->where('reason', StockMovementReason::OrderCreated->value)->where('variant_id', $m->id)->exists())->toBeTrue()
        ->and($order->partLines($items[0]))->toContain(__('bundles.part_line', ['name' => 'Футболка (Размер: M)', 'qty' => 2]));

    // Documents name the size (BN-66).
    $this->get(route('order.thanks', ['uuid' => $order->uuid]))->assertOk();
    expect(view('storefront.partials.bundle-order-lines', ['lines' => $order->partLines($items[1])])->render())->toContain('Футболка (Размер: L)');
});

it('creates nothing when the choice stopped being valid between the page and the order (BN-65)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    // Behind the back of every observer: only the locked row can tell.
    DB::table('product_variants')->where('id', $m->id)->update(['is_active' => false]);

    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(0)->and($cart->items()->count())->toBe(1)->and($l->refresh()->stock_qty)->toBe(5);
});

it('reads the switches again under the lock of a sale (BN-56)', function (string $switch): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    // Turned off by another process after this one has read its settings.
    app(CatalogSettings::class)->refresh();
    expect(app(CatalogSettings::class)->{$switch})->toBeTrue();
    DB::table('settings')->where('group', 'catalog')->where('name', $switch)->update(['payload' => 'false']);

    expect(fn () => app(OrderService::class)->createFromCart($cart, checkoutData()))->toThrow(CartChangedException::class);
    // The next request reads them on, then they are turned off again under its feet.
    DB::table('settings')->where('group', 'catalog')->where('name', $switch)->update(['payload' => 'true']);
    app(CatalogSettings::class)->refresh();
    DB::table('settings')->where('group', 'catalog')->where('name', $switch)->update(['payload' => 'false']);
    expect(fn () => app(OrderService::class)->createReservation($bundle->refresh(), reservationData(1), null, [$shirt->id => $m->id]))->toThrow(SalesException::class);
    expect(Order::query()->count())->toBe(0)->and($m->refresh()->stock_qty)->toBe(2)->and($m->reserved_qty)->toBe(0);
})->with(['bundle_choice_enabled', 'bundles_enabled']);

it('names the chosen variant when a size runs short (BN-65)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $l->id], [$shirt->id => $m->id]);
    app(CartService::class)->add($cart, $shirt, 2, $m->id);

    try {
        app(OrderService::class)->createFromCart($cart, checkoutData());
        $this->fail('The checkout had to be refused.');
    } catch (CartChangedException $e) {
        expect($e->reasons)->toBe([__('bundles.checkout.short', ['bundle' => 'Набор болельщика', 'name' => 'Футболка (Размер: M)', 'available' => 1])]);
    }
});

it('reserves the chosen variant and keeps the choice of a request (BN-65, BN-66)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();

    expect(fn () => app(OrderService::class)->createReservation($bundle, reservationData(1)))->toThrow(SalesException::class);
    expect(fn () => app(OrderService::class)->createReservation($bundle, reservationData(3), null, [$shirt->id => $m->id]))->toThrow(SalesException::class);
    $reservation = app(OrderService::class)->createReservation($bundle, reservationData(2), null, [$shirt->id => $m->id]);
    expect($m->refresh()->reserved_qty)->toBe(2)->and($l->refresh()->reserved_qty)->toBe(0)
        ->and($reservation->items()->sole()->bundle_choice)->toBe($shirt->id.':'.$m->id);

    Livewire::test(BundleInquiryForm::class, ['productId' => $bundle->id])
        ->set('choice', [$shirt->id => $l->id])
        ->assertOk();
    // A request is possible in the mode «Заявка».
    $bundle->update(['sales_mode' => SalesMode::Inquiry]);
    $inquiry = app(OrderService::class)->createInquiry($bundle->refresh(), inquiryData(), null, [$shirt->id => $l->id]);
    $line = $inquiry->items()->sole();

    expect($inquiry->type)->toBe(OrderType::Inquiry)->and($line->bundle_choice)->toBe($shirt->id.':'.$l->id)
        ->and($line->variant_label)->toBe('Футболка: Размер: L')->and($line->variant_id)->toBeNull()
        ->and($line->displayName())->toBe('Набор болельщика (Футболка: Размер: L)')->and($line->is_bundle)->toBeFalse();
    expect(fn () => app(OrderService::class)->createInquiry($bundle, inquiryData()))->toThrow(SalesException::class);
});

it('keeps lines with different choices apart in the order editor and adds none unresolved (NF-161)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet([0, 5, 5]);
    $order = app(OrderService::class)->createFromCart(choiceCart($bundle, [$shirt->id => $m->id], [$shirt->id => $l->id]), checkoutData());
    $admin = User::factory()->admin()->create();
    $order->load('items');
    [$first, $second] = [$order->items[0], $order->items[1]];
    $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($first, 2), EditItem::fromItem($second)]]);

    app(OrderEditor::class)->apply($order->id, (int) $order->version, $data, $admin);

    expect($order->items()->orderBy('id')->pluck('qty')->all())->toBe([2, 1])
        ->and($l->refresh()->stock_qty)->toBe(4)->and($m->refresh()->stock_qty)->toBe(3);

    $add = EditData::fromOrder($order->refresh()->load('items'));
    $add = $add->with(['items' => [...$add->items, new EditItem(null, $bundle->id, null, 1)]]);
    expect(fn () => app(OrderEditor::class)->apply($order->id, (int) $order->refresh()->version, $add, $admin))
        ->toThrow(SalesException::class, __('bundles.choice.required', ['name' => 'Футболка']));
});

it('returns the chosen variant to its own stock (BN-68)', function (): void {
    returnsOn();
    $admin = returnAdmin();
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    $order = app(OrderService::class)->createFromCart(choiceCart($bundle, [$shirt->id => $m->id]), checkoutData());

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        app(OrderService::class)->changeStatus($order, $status);
    }

    $line = $order->items()->with('components')->sole();
    $part = $line->components->firstWhere('variant_id', $m->id);
    returned($order->refresh(), [['order_item_id' => $line->id, 'order_item_component_id' => $part->id, 'qty' => 1, 'disposition' => 'restock']], user: $admin);

    expect($m->refresh()->stock_qty)->toBe(2)->and($l->refresh()->stock_qty)->toBe(5);
});

it('edits, previews, copies and journals a choosable row in the admin panel (BN-69)', function (): void {
    ['bundle' => $bundle, 'scarf' => $scarf, 'shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet();
    $this->actingAs(User::factory()->admin()->create());

    $edit = Livewire::test(EditProduct::class, ['record' => $bundle->id]);
    expect(array_values($edit->get('data.bundle_rows'))[1])->toMatchArray(['unit' => 'c:'.$shirt->id, 'choice' => 'any']);
    $edit->assertSee('Размер: M — 2')->assertSee(__('bundles.admin.can_assemble', ['qty' => 7]));

    // A save that changes nothing of the composition keeps the version.
    $edit->fillForm(['name' => 'Набор 2'])->call('save')->assertHasNoFormErrors();
    expect($bundle->refresh()->bundle_version)->toBe(1);

    $edit->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$scarf->id, 'qty' => 1], 'b' => ['unit' => 'c:'.$shirt->id, 'qty' => 1, 'choice' => 'list', 'variants' => [$m->id, $l->id]]])
        ->call('save')->assertHasNoFormErrors();
    expect($bundle->refresh()->bundle_version)->toBe(2)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::BundleCompositionChanged->value)->latest('id')->first()->data['now'])
        ->toBe(['SCARF × 1', 'SHIRT[SHIRT-L|SHIRT-M] × 1']);

    $copy = app(ProductDuplicator::class)->duplicate($bundle);
    expect($copy->bundle_has_choice)->toBeTrue()
        ->and(app(BundleLoader::class)->rows([$copy->id])[$copy->id][1]->choiceList)->toEqualCanonicalizing([$m->id, $l->id]);

    Livewire::test(ListProducts::class)->filterTable('bundle_choice')->assertCanSeeTableRecords([$bundle, $copy])->assertCanNotSeeTableRecords([$scarf])
        ->assertSee(__('bundles.choice.admin.with_choice'));

    // With the choice off the row is named as such and cannot be saved, a concrete variant can.
    bundlesOn(['bundle_choice_enabled' => false]);
    $off = Livewire::test(EditProduct::class, ['record' => $bundle->id])->assertSee(__('bundles.choice.admin.off'));
    $off->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$scarf->id, 'qty' => 1], 'b' => ['unit' => 'c:'.$shirt->id, 'qty' => 2]])->call('save')->assertHasFormErrors();
    $off->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$scarf->id, 'qty' => 1], 'b' => ['unit' => 'v:'.$m->id, 'qty' => 1]])->call('save')->assertHasNoFormErrors();
    expect($bundle->refresh()->bundle_has_choice)->toBeFalse()->and(BundleItemVariant::query()->whereIn('bundle_item_id', $bundle->bundleItems()->pluck('id'))->count())->toBe(0);
});

it('never lets an unresolved row reach a price, a demand or a snapshot (NF-161)', function (): void {
    ['bundle' => $bundle] = choiceSet();
    $part = BundleChoice::open(app(BundleLoader::class)->parts([$bundle->id])[$bundle->id])[0];

    expect(fn () => $part->unit())->toThrow(LogicException::class)
        ->and(fn () => $part->unitKey())->toThrow(LogicException::class)
        ->and(fn () => app(BundlePricer::class)->retailSum([$part]))->toThrow(LogicException::class)
        ->and(fn () => app(BundlePricer::class)->cost([$part]))->toThrow(LogicException::class);
    // The diagnostics work with choosable rows.
    expect(app(BundleDoctor::class)->run()['problems'])->toBe([]);
});

it('adds at most seven queries to the card and four to the cart, however many variants and lines (NF-160)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l, 'scarf' => $scarf] = choiceSet([5, 5, 5]);
    $count = function (Closure $work): int {
        $work();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $page = fn (Product $product): int => $count(fn () => $this->get('/product/'.$product->refresh()->slug)->assertOk());

    expect($page($bundle) - $page($scarf))->toBeLessThanOrEqual(7);

    $summary = fn (Cart $cart): int => $count(fn () => app(CartService::class)->summary($cart->refresh()));
    $plain = $summary(cartWith($scarf));
    $with = choiceCart($bundle, [$shirt->id => $m->id], [$shirt->id => $l->id]);

    expect($summary($with) - $plain)->toBeLessThanOrEqual(4)
        // The refresh of the caches of an unchanged bundle: its rows, lists, products and variants.
        ->and($count(fn () => app(BundleAggregator::class)->refresh([$bundle->id])))->toBeLessThanOrEqual(7);
});

it('rolls the choice back and forward, dropping the lines the old key cannot hold (NF-162)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'scarf' => $scarf] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    app(CartService::class)->add($cart, $scarf);
    $migration = require database_path('migrations/2026_12_31_100001_add_bundle_choice.php');

    $migration->down();
    expect(Schema::hasTable('bundle_item_variants'))->toBeFalse()->and(Schema::hasColumn('cart_items', 'bundle_choice'))->toBeFalse()
        ->and(DB::table('cart_items')->pluck('product_id')->all())->toBe([$scarf->id]);
    $migration->up();
    expect(DB::table('cart_items')->value('bundle_choice'))->toBe('');
})->skip(fn () => DB::getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL');

it('takes over every later change of the bundle switches stored by another process (BN-56)', function (): void {
    $settings = app(CatalogSettings::class);
    $features = app(BundleFeatures::class);
    $store = fn (string $name, bool $value) => DB::table('settings')
        ->where('group', CatalogSettings::group())->where('name', $name)->update(['payload' => json_encode($value)]);

    expect($settings->bundle_choice_enabled)->toBeFalse();

    // Another process turns the choice on, then off again, while this one keeps its settings object.
    $store('bundle_choice_enabled', true);
    $features->syncUnderLock();
    expect($settings->bundle_choice_enabled)->toBeTrue();

    $store('bundle_choice_enabled', false);
    $features->syncUnderLock();
    expect($settings->bundle_choice_enabled)->toBeFalse();
});

it('keeps a switch this process changed and did not save (BN-56)', function (): void {
    $settings = app(CatalogSettings::class);
    $settings->bundles_enabled = true;

    app(BundleFeatures::class)->syncUnderLock();

    expect($settings->bundles_enabled)->toBeTrue();
});

it('locks the two switches with the service fields when the catalog settings are saved (BN-56)', function (): void {
    expect(BundleFeatures::LOCKED_SWITCHES)->toBe(['bundle_choice_enabled', 'bundles_enabled'])
        ->and(file_get_contents(app_path('Filament/Pages/Settings/ManageCatalogSettings.php')))
        ->toContain('...BundleFeatures::LOCKED_SWITCHES');
});
