<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\OrderStatus;
use App\Exceptions\CartChangedException;
use App\Exceptions\SalesException;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Livewire\Storefront\BundleAddToCart;
use App\Models\Cart;
use App\Models\Category;
use App\Models\FeedBuild;
use App\Models\Import;
use App\Models\ImportIssue;
use App\Models\OrderItemComponent;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderItemSearch;
use App\Services\Orders\OrderService;
use App\Services\Variants\VariantService;
use App\Services\Warehouse\UnitSearch;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/*
 * Acceptance scenario 51 of version 3.6.1 (TZ section 43.11). The parallel part (step 11) is
 * ParallelBundleChoiceMysqlTest; what needs a phone or the Mini App is in the manual check list of docs/PROGRESS.md.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Storage::fake('local');
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('51. turns the choice on, sells, edits and returns a bundle with a chosen size, and turns it off', function (): void {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $scarf = sellable(['name' => 'Шарф', 'sku' => 'SCARF', 'base_price' => '1500.00', 'stock_qty' => 20]);
    $size = optionWith('Размер', ['S', 'M', 'L']);
    $shirt = variantCard(['name' => 'Футболка', 'sku' => 'SHIRT', 'base_price' => '1500.00'], $size);
    [$s, $m, $l] = array_map(
        fn (int $i) => variantOf($shirt, [$size->values[$i]], ['sku' => 'SHIRT-'.['S', 'M', 'L'][$i], 'base_price' => '1500.00', 'stock_qty' => [0, 2, 5][$i], 'sort_order' => $i]),
        [0, 1, 2],
    );
    $import = fn (): Import => ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Название', 'Категория', 'Цена', 'Состав комплекта', 'Скидка комплекта'],
        ['BY-FILE', 'Из файла', 'Посуда', '', 'SCARF; SHIRT[*]', '10%'],
    ])));

    // 1. Bundles are on, nothing else was touched.
    bundlesOn();
    $plain = makeBundle([[$scarf, 2]], attributes: ['name' => 'Два шарфа', 'sku' => 'TWO']);
    expect(app(CatalogSettings::class)->bundle_choice_enabled)->toBeFalse()
        ->and(app(UnitSearch::class)->search('SHIRT', forBundle: true))->not->toHaveKey('c:'.$shirt->id);
    Queue::fake();
    $file = $import();
    expect(ImportIssue::query()->where('import_id', $file->id)->value('message'))->toBe(__('bundles.errors.choice_off'));

    // 2. The administrator turns the choice on and builds the set.
    Livewire::test(ManageCatalogSettings::class)->set('data.bundle_choice_enabled', true)->call('save')->assertHasNoFormErrors();
    expect(app(UnitSearch::class)->search('SHIRT', forBundle: true))->toHaveKey('c:'.$shirt->id);
    Livewire::withQueryParams(['kind' => 'bundle'])->test(CreateProduct::class)
        ->fillForm(['name' => 'Набор болельщика', 'sku' => 'FAN', 'category_id' => Category::factory()->create()->id, 'unit' => 'шт'])
        ->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$scarf->id, 'qty' => 1], 'b' => ['unit' => 'c:'.$shirt->id, 'qty' => 1, 'choice' => 'any']])
        ->fillForm(['bundle_price_mode' => BundlePriceMode::Percent->value, 'bundle_discount' => '10'])
        ->assertSee(__('bundles.admin.can_assemble', ['qty' => 7]))
        ->call('create')
        ->assertHasNoFormErrors();
    $bundle = Product::query()->where('sku', 'FAN')->sole();
    expect($bundle->final_price)->toBe('2700.00')->and($bundle->bundle_parts_price)->toBe('3000.00');

    // 3. The list links to the page.
    $list = (string) $this->get('/catalog')->assertOk()->getContent();
    expect($list)->toContain('Набор болельщика', 'data-action="select"');

    // 4. The page: S is not available; without a choice nothing is added; two sets with M and one with L.
    $page = (string) $this->get('/product/'.$bundle->slug)->assertOk()->getContent();
    expect($page)->toMatch('/value="'.$s->id.'"[^>]*disabled/');
    Livewire::test(BundleAddToCart::class, ['productId' => $bundle->id])->call('add')->assertSee(__('bundles.choice.required', ['name' => 'Футболка']));
    $carts = app(CartService::class);
    $cart = Cart::factory()->create();
    $carts->add($cart, $bundle, 2, null, [$shirt->id => $m->id]);
    $carts->add($cart, $bundle->refresh(), 1, null, [$shirt->id => $l->id]);
    $lines = $carts->summary($cart)->lines;
    expect([$lines[0]->bundle->text(), $lines[0]->qty, $lines[0]->currentPrice])->toBe(['Шарф × 1, Футболка (Размер: M) × 1', 2, 270000])
        ->and([$lines[1]->bundle->text(), $lines[1]->qty, $lines[1]->currentPrice])->toBe(['Шарф × 1, Футболка (Размер: L) × 1', 1, 270000]);

    // 5. Forged choices change nothing.
    $other = variantOf(variantCard(['sku' => 'CAP'], $colour = optionWith('Цвет', ['синий'])), [$colour->values[0]], ['stock_qty' => 3]);

    foreach ([[], ['choice' => [$shirt->id => $other->id]], ['choice' => [$other->product_id => $other->id]]] as $data) {
        $this->postJson('/cart/add', ['product_id' => $bundle->id, ...$data])->assertStatus(422);
    }

    expect($cart->items()->count())->toBe(2);

    // 6. A third set with M does not fit.
    expect($carts->add($cart, $bundle->refresh(), 1, null, [$shirt->id => $m->id])->addedQty)->toBe(0);

    // 7. Checkout.
    $orders = app(OrderService::class);
    $order = $orders->createFromCart($cart, checkoutData());
    $items = $order->items()->with('components')->orderBy('id')->get();
    expect($items->map(fn ($item) => $item->components->pluck('qty')->all())->all())->toBe([[2, 2], [1, 1]])
        ->and([$m->refresh()->stock_qty, $l->refresh()->stock_qty, $scarf->refresh()->stock_qty])->toBe([0, 4, 17])
        ->and(StockMovement::query()->where('variant_id', $m->id)->whereNotNull('bundle_skus')->exists())->toBeTrue()
        ->and($bundle->refresh()->stock_qty)->toBe(4);

    // 8. Documents name the sizes.
    expect($order->partLines($items[0])[1])->toBe(__('bundles.part_line', ['name' => 'Футболка (Размер: M)', 'qty' => 2]))
        ->and($order->partLines($items[1])[1])->toBe(__('bundles.part_line', ['name' => 'Футболка (Размер: L)', 'qty' => 1]));

    // 9. The editor: the L line grows; S is refused; another L joins the L line.
    $editor = app(OrderEditor::class);
    $apply = function (array $items) use ($editor, $order, $admin): void {
        $order->refresh()->load('items');
        $editor->apply($order->id, (int) $order->version, EditData::fromOrder($order)->with(['items' => $items]), $admin);
    };
    $stored = fn (int ...$qty): array => array_map(fn ($item, $n) => EditItem::fromItem($item, $n), $order->items()->orderBy('id')->get()->all(), $qty);
    $apply($stored(2, 2));
    expect($l->refresh()->stock_qty)->toBe(3);
    expect(fn () => $apply([...$stored(2, 2), new EditItem(null, $bundle->id, null, 1, choice: [$shirt->id => $s->id])]))->toThrow(SalesException::class);
    $apply([...$stored(2, 2), new EditItem(null, $bundle->id, null, 1, choice: [$shirt->id => $l->id])]);
    expect($order->items()->orderBy('id')->pluck('qty')->all())->toBe([2, 3])->and($l->refresh()->stock_qty)->toBe(2);

    // 10. One T-shirt M comes back: to its own size, at its share of the price.
    returnsOn();

    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        $orders->changeStatus($order->refresh(), $status);
    }

    $line = $order->items()->with('components')->orderBy('id')->firstOrFail();
    $part = $line->components->firstWhere('variant_id', $m->id);
    $return = returned($order->refresh(), [['order_item_id' => $line->id, 'order_item_component_id' => $part->id, 'qty' => 1, 'disposition' => 'restock']], user: returnAdmin());
    expect($m->refresh()->stock_qty)->toBe(1)
        ->and((string) $return->items()->sole()->amount)->toBe('1350.00');

    // 12. L is switched off: the set sells with M, the line with L asks to choose again.
    $open = Cart::factory()->create();
    $carts->add($open, $bundle->refresh(), 1, null, [$shirt->id => $l->id]);
    app(VariantService::class)->update($l, ['is_active' => false]);
    expect($carts->summary($open)->lines[0]->issue)->toBe(__('bundles.choice.unavailable'))
        ->and($bundle->refresh()->bundle_issue)->toBeNull();
    $kept = $orders->createFromCart(tap(Cart::factory()->create(), fn (Cart $c) => $carts->add($c, $bundle->refresh(), 1, null, [$shirt->id => $m->id])), checkoutData());
    app(VariantService::class)->update($l->refresh(), ['is_active' => true]);

    // 13. The choice is switched off.
    Livewire::test(ManageCatalogSettings::class)->set('data.bundle_choice_enabled', false)->call('save')->assertHasNoFormErrors();
    expect($bundle->refresh()->bundle_issue?->value)->toBe('choice_off')
        ->and((string) $this->get('/product/'.$bundle->slug)->getContent())->toContain(__('sales.actions.out_of_stock'))
        ->and(app(OrderItemSearch::class)->options('Набор болельщика'))->toBe([]);
    expect(fn () => $orders->createFromCart($open, checkoutData()))->toThrow(CartChangedException::class);
    $orders->createFromCart(cartWith($plain->refresh()), checkoutData());
    $before = $m->refresh()->stock_qty;
    $orders->changeStatus($kept, OrderStatus::Cancelled, $admin);
    expect($m->refresh()->stock_qty)->toBe($before + 1)
        ->and(OrderItemComponent::query()->count())->toBeGreaterThan(0);

    // 14. The feed with bundles: the ordinary one is there, the one with a choice is not.
    feedSettings();
    bundlesOn(['bundle_feed_enabled' => true, 'bundle_choice_enabled' => true]);
    DB::table('products')->where('id', $bundle->id)->update(['bundle_issue' => null]);
    expect(feedNames(builtFeed()))->toContain('Два шарфа')->not->toContain('Набор болельщика')
        ->and(FeedBuild::query()->latest('id')->first()->skipped['bundle_choice'])->toBe(1);
});
