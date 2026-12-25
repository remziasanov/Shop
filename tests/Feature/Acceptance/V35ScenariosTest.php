<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PriceChangeSource;
use App\Enums\ReturnState;
use App\Exceptions\BundleException;
use App\Filament\Resources\DiscountRules\Pages\CreateDiscountRule;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductRelation;
use App\Models\PromoCode;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleEditor;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartService;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Export\CatalogExporter;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Returns\ReturnService;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use App\Settings\CatalogSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/*
 * Acceptance scenarios 47 and 48 of version 3.5 (TZ section 43). The parallel part of 47 is ParallelBundleMysqlTest;
 * what needs a browser, a phone or the Mini App is in the manual check list of docs/PROGRESS.md.
 */

beforeEach(function (): void {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('47. assembles, sells, edits and returns one thing of a bundle', function (): void {
    $turka = sellable(['name' => 'Турка', 'sku' => 'TURKA', 'base_price' => '1290.00', 'stock_qty' => 5]);
    $coffee = sellable(['name' => 'Кофе 250 г', 'sku' => 'COFFEE', 'base_price' => '640.00', 'stock_qty' => 7]);
    $spoon = sellable(['name' => 'Ложка', 'sku' => 'SPOON', 'base_price' => '180.00', 'stock_qty' => 20]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    // Before the switch: no type, no composition, no bundle in the list.
    Livewire::test(ListProducts::class)->assertTableFilterHidden('kind')->assertActionHidden('createBundle');
    Livewire::test(EditProduct::class, ['record' => $turka->getRouteKey()])->assertDontSee('Состав комплекта');
    $this->artisan('shop:bundles')->assertSuccessful();

    bundlesOn();
    $bundle = makeBundle([[$turka, 1], [$coffee, 2], [$spoon, 1]], attributes: ['name' => 'Набор для кофе', 'sku' => 'NABOR-KOFE']);
    $quote = app(BundleAvailability::class)->quote([$bundle->id])[$bundle->id];

    expect($quote->qty)->toBe(3)
        ->and($quote->limiting->productId)->toBe($coffee->id)
        ->and((string) $bundle->bundle_parts_price)->toBe('2750.00')
        ->and((string) $bundle->base_price)->toBe('2475.00');

    // A bundle inside a bundle and a type change are refused.
    expect(fn () => app(BundleEditor::class)->save($bundle, [['unit' => 'p:'.$bundle->id, 'qty' => 2]], $bundle->bundle_price_mode, '10'))->toThrow(BundleException::class);
    expect(fn () => $turka->update(['kind' => 'bundle']))->toThrow(BundleException::class);
    $turka->refresh();

    $page = (string) $this->get('/product/'.$bundle->slug)->assertOk()->getContent();
    expect($page)->toContain('Комплект', 'По отдельности', 'Выгода', "2\u{202F}475", "2\u{202F}750");

    $coffee->update(['base_price' => '700.00']);
    expect((string) $bundle->refresh()->base_price)->toBe('2583.00')
        ->and(PriceHistory::query()->where('product_id', $bundle->id)->where('source', PriceChangeSource::Bundle->value)->exists())->toBeTrue();
    $coffee->update(['base_price' => '640.00']);

    // Anna: two sets and four packs apart.
    PromoCode::factory()->create(['code' => 'SALE5', 'value' => '5', 'applies_to_discounted' => false]);
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($bundle->refresh(), 2)->create(['cart_id' => $cart->id]);
    CartItem::factory()->forProduct($coffee->refresh(), 4)->create(['cart_id' => $cart->id]);
    $carts = app(CartService::class);
    $summary = $carts->summary($cart->refresh());

    expect($summary->canProceed())->toBeFalse()->and($summary->lines[1]->maxQty)->toBe(3)->and($summary->lines[1]->issue)->toContain('и отдельно, и в комплекте');

    $carts->update($cart, $coffee->id, 2);
    $cart->forceFill(['promo_code' => 'SALE5'])->save();
    $order = app(OrderService::class)->createFromCart($cart->refresh(), checkoutData());
    $line = $order->items()->with('components')->where('is_bundle', true)->sole();

    expect((string) $line->total)->toBe('4950.00')
        ->and($line->components->pluck('amount')->map(fn ($a): string => (string) $a)->all())->toBe(['2322.00', '2304.00', '324.00'])
        ->and((string) $order->promo_discount)->toBe('64.00')
        ->and([$turka->refresh()->stock_qty, $coffee->refresh()->stock_qty, $spoon->refresh()->stock_qty])->toBe([3, 1, 18])
        ->and($bundle->refresh()->stock_qty)->toBe(0);

    $movement = StockMovement::query()->where('product_id', $coffee->id)->latest('id')->firstOrFail();
    expect([$movement->stock_delta, $movement->bundle_qty, $movement->bundle_skus])->toBe([-6, 4, 'NABOR-KOFE']);

    // Ten packs arrive: the cache follows without the command.
    app(StockService::class)->receive([new StockQuantity($coffee->id, null, 10)]);
    expect($bundle->refresh()->stock_qty)->toBe(3);

    // The catalog composition changes; Anna's order keeps its snapshot.
    app(BundleEditor::class)->save($bundle, [['unit' => 'p:'.$turka->id, 'qty' => 1], ['unit' => 'p:'.$coffee->id, 'qty' => 3], ['unit' => 'p:'.$spoon->id, 'qty' => 1]], $bundle->bundle_price_mode, '10');
    expect($line->components()->pluck('unit_qty')->all())->toBe([1, 2, 1]);

    $data = EditData::fromOrder($order->load('items'));
    $items = $order->items->map(fn ($item): EditItem => EditItem::fromItem($item, $item->is_bundle ? 3 : null))->all();
    app(OrderEditor::class)->apply($order->id, (int) $order->version, $data->with(['items' => $items]), $admin);
    $line->refresh();

    expect((string) $line->total)->toBe('7425.00')
        ->and($line->components()->pluck('qty')->all())->toBe([3, 6, 3])
        ->and((string) $line->components()->orderBy('position')->skip(1)->first()->amount)->toBe('3456.00');

    // The spoon is switched off: the set needs attention and cannot be bought.
    $spoon->refresh()->update(['is_active' => false]);
    expect($bundle->refresh()->bundle_issue)->not->toBeNull();
    $spoon->update(['is_active' => true]);
    expect($bundle->refresh()->bundle_issue)->toBeNull();

    // One pack of coffee out of the set is returned and written off.
    foreach ([OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
        app(OrderService::class)->changeStatus($order->refresh(), $status);
    }
    returnsOn();
    $manager = returnAdmin();
    $coffeeStock = $coffee->refresh()->stock_qty;
    $returnOne = function (Order $of, int $position, int $qty, string $disposition) use ($manager) {
        $item = $of->items()->with('components')->where('is_bundle', true)->sole();

        return app(ReturnService::class)->create($of->id, ['reason' => 'defect', 'lines' => [
            ['order_item_id' => $item->id, 'order_item_component_id' => $item->components[$position]->id, 'qty' => $qty, 'disposition' => $disposition],
        ]], $manager);
    };
    $return = postReturn($returnOne($order->refresh(), 1, 1, 'writeoff'), $manager);

    expect((string) $return->items->sum('amount') === '576' || (float) $return->items->sum('amount') === 576.0)->toBeTrue()
        ->and($coffee->refresh()->stock_qty)->toBe($coffeeStock)
        ->and($order->refresh()->return_state)->toBe(ReturnState::Partial)
        ->and($line->refresh()->returned_qty)->toBe(0);

    // The export carries the composition.
    Storage::fake('local');
    $path = Storage::disk('local')->path('catalog.xlsx');
    app(CatalogExporter::class)->export([], $path);
    $cells = [];

    foreach (SimpleExcelReader::create($path)->getRows() as $row) {
        $cells[$row['Артикул']] = $row['Состав комплекта'] ?? '';
    }

    expect($cells['NABOR-KOFE'])->toBe('TURKA×1; COFFEE×3; SPOON×1');

    // Switched off: the set is gone from the shop, the order keeps working.
    bundlesOn(['bundles_enabled' => false]);
    $this->get('/product/'.$bundle->slug)->assertNotFound();
    expect($order->refresh()->items()->with('components')->where('is_bundle', true)->sole()->components)->toHaveCount(3);
    expect($returnOne($order->refresh(), 0, 1, 'restock'))->not->toBeNull();
});

it('48. offers a pair at a discount with one button', function (): void {
    $phone = sellable(['name' => 'Смартфон', 'sku' => 'PHONE', 'base_price' => '24990.00', 'stock_qty' => 10]);
    $case = sellable(['name' => 'Чехол', 'sku' => 'CASE', 'base_price' => '1200.00', 'stock_qty' => 10]);
    $glass = sellable(['name' => 'Стекло', 'sku' => 'GLASS', 'base_price' => '600.00', 'stock_qty' => 10]);
    ProductRelation::factory()->create(['product_id' => $phone->id, 'related_product_id' => $case->id, 'type' => 'bought_together']);
    $admin = User::factory()->admin()->create();
    $queries = function (): int {
        $this->get('/product/smartfon-48');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/product/smartfon-48')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $phone->update(['slug' => 'smartfon-48']);

    // Before: no block, no type.
    expect((string) $this->get('/product/smartfon-48')->getContent())->not->toContain('data-together');
    $this->actingAs($admin);
    Livewire::test(CreateDiscountRule::class)->assertFormFieldExists('type', fn ($field): bool => ! array_key_exists('together', $field->getOptions()));
    auth()->logout();

    togetherOn();
    expect((string) $this->get('/product/smartfon-48')->getContent())->not->toContain('data-together');
    discountsOn();
    $before = $queries();

    app(DiscountRuleSaver::class)->save(null, [
        'name' => 'Чехол к телефону', 'public_name' => 'Чехол к телефону', 'is_active' => true, 'type' => 'together', 'value' => '20',
        'scope' => 'products', 'product_ids' => [$phone->id], 'companion_ids' => [$case->id, $glass->id],
        'group_ids' => [CustomerGroup::guest()->id, CustomerGroup::retail()->id], 'show_hint' => true,
    ], $admin);
    $rule = app(DiscountRuleRepository::class)->active()[0];
    $manager = User::factory()->manager()->create();
    expect($manager->can('view', DiscountRule::findOrFail($rule->id)))->toBeTrue()
        ->and(fn () => app(DiscountRuleSaver::class)->setActive(DiscountRule::findOrFail($rule->id), false, $manager))->toThrow(AuthorizationException::class);

    $html = (string) $this->get('/product/smartfon-48')->getContent();
    expect($html)->toContain('Вместе дешевле', '960', "25\u{202F}950", '240', 'Добавить оба в корзину')
        ->not->toContain('data-related="bought-together"')
        ->and($queries() - $before)->toBeLessThanOrEqual(3);

    // A signed-in wholesale buyer's group is not in the rule: no block.
    $wholesale = CustomerGroup::query()->where('code', 'opt')->firstOrFail();
    signInCustomer($this, makeCustomer(['customer_group_id' => $wholesale->id]));
    expect((string) $this->get('/product/smartfon-48')->assertOk()->getContent())->not->toContain('data-together');
    $this->flushSession();

    $carts = app(CartService::class);
    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertOk();
    $cart = Cart::query()->latest('id')->firstOrFail();
    $pricing = fn (Cart $of): int => app(CartPricing::class)->for($of, $carts->summary($of->refresh()))->autoDiscount();
    expect($pricing($cart))->toBe(24000)->and($carts->summary($cart)->itemsTotal - 24000)->toBe(2595000);

    // Three cases and a glass, one phone: still one pair; two phones: two.
    $carts->update($cart, $case->id, 3);
    $carts->add($cart, $glass->refresh());
    expect($pricing($cart))->toBe(24000);
    $carts->update($cart, $phone->id, 2);
    expect($pricing($cart))->toBe(48000);

    // A product outside the rule, and a companion that is out of stock.
    $other = sellable();
    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $other->id])->assertStatus(422);
    $case->forceFill(['stock_qty' => 0])->save();
    $count = CartItem::query()->count();
    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $case->id])->assertStatus(422);
    expect(CartItem::query()->count())->toBe($count);
    $case->forceFill(['stock_qty' => 10])->save();

    $carts->remove($cart, $phone->id);
    expect($pricing($cart))->toBe(0);
    $lonely = cartWith($phone);
    expect(app(CartPricing::class)->for($lonely, $carts->summary($lonely))->togetherHints[0]['text'])->toBe('Добавьте «Чехол» — скидка 20 %');

    $carts->add($cart, $phone->refresh());
    $order = app(OrderService::class)->createFromCart($cart->refresh(), checkoutData());
    $line = $order->items->firstWhere('product_id', $case->id);
    expect($order->discounts()->sole()->name)->toBe('Чехол к телефону')->and((string) $line->auto_discount)->toBe('240.00');

    // Removing the phone in the editor takes the discount off.
    $data = EditData::fromOrder($order->load('items'));
    $items = $order->items->where('product_id', '!=', $phone->id)->map(fn ($item): EditItem => EditItem::fromItem($item))->values()->all();
    app(OrderEditor::class)->apply($order->id, (int) $order->version, $data->with(['items' => $items]), $admin);
    expect((string) $order->refresh()->auto_discount)->toBe('0.00');

    // A code that does not combine: the better of the two.
    PromoCode::factory()->create(['code' => 'TEN', 'value' => '10']);
    $coded = cartWith($phone, $case);
    $coded->forceFill(['promo_code' => 'TEN'])->save();
    $result = app(CartPricing::class)->for($coded, $carts->summary($coded->refresh()));
    expect($result->discount())->toBe(261900)->and($result->autoDiscount())->toBe(0);

    togetherOn(false);
    app(CatalogSettings::class)->refresh();
    expect((string) $this->get('/product/smartfon-48')->getContent())->not->toContain('data-together')
        ->and($pricing($cart))->toBe(0)
        ->and((string) $order->refresh()->discounts()->sole()->name)->toBe('Чехол к телефону');
});
