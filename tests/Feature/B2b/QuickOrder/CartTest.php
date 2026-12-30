<?php

declare(strict_types=1);

use App\Livewire\Storefront\CheckoutForm;
use App\Livewire\Storefront\QuickOrder;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\Product;
use App\Services\Cart\CartService;
use App\Services\Cart\QuickOrderAdder;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

/*
 * QO-05: «Добавить в корзину» supplements the cart through CartService and creates no order.
 */

beforeEach(function (): void {
    quickOrderOn();
    sales(['min_order_amount' => 0]);
});

/** @return Collection<int, Product> */
function quickProducts(int $count): Collection
{
    return Product::factory()->count($count)->inCategory(Category::factory()->create())
        ->create(['stock_qty' => 50, 'base_price' => '10.00']);
}

it('adds the ready lines in batches of 50 and leaves the rest (QO-05)', function (): void {
    quickCustomer();
    $products = quickProducts(120);
    $component = quickParsed($products->map(fn (Product $p): string => $p->sku.' 2')->implode("\n")."\nNONE 1");

    $component->call('add')->assertSet('adding', true)->assertSet('toAdd', 120);
    $component->call('addStep')->assertSet('added', 50)->assertSet('adding', true);
    $component->call('addStep')->call('addStep')->assertSet('added', 120)->assertSet('adding', false)
        ->assertSee('Добавлено в корзину позиций: 120.');

    expect(CartItem::query()->count())->toBe(120)->and((int) CartItem::query()->sum('qty'))->toBe(240)
        ->and(Order::query()->count())->toBe(0)
        ->and(array_column($component->get('rows'), 'sku'))->toBe(['NONE']);
});

it('increases a row that is in the cart and never replaces the cart (QO-05)', function (): void {
    quickCustomer();
    [$first, $second] = quickProducts(2)->all();
    $carts = app(CartService::class);
    $carts->add($carts->getOrCreate(request()), $first, 3);

    quickAdd(quickParsed($first->sku." 2\n".$second->sku));

    expect(CartItem::query()->where('product_id', $first->id)->value('qty'))->toBe(5)
        ->and(CartItem::query()->where('product_id', $second->id)->value('qty'))->toBe(1);
});

it('leaves 200 rows in the cart and marks the others (QO-05)', function (): void {
    quickCustomer();
    $products = quickProducts(215);
    $carts = app(CartService::class);
    $cart = $carts->getOrCreate(request());
    foreach ($products->take(10) as $product) {
        CartItem::factory()->forProduct($product)->create(['cart_id' => $cart->id]);
    }

    // 200 new articles at most per list: 5 stay over.
    quickOrderOn(['quick_order_max_lines' => 300]);
    $component = quickAdd(quickParsed($products->slice(10)->map(fn (Product $p): string => $p->sku)->implode("\n")));

    expect(CartItem::query()->count())->toBe(200)->and($component->get('rows'))->toHaveCount(15);
    $component->assertSee('В корзине уже 200 позиций');
});

it('keeps a line the cart refuses, with the reason, and does not try it again (QO-05)', function (): void {
    quickCustomer();
    [$one, $two] = quickProducts(2)->all();
    $rows = quickParsed($one->sku."\n".$two->sku)->get('rows');
    $rows[1]['error'] = 'Отказ';

    $result = app(QuickOrderAdder::class)->step($rows, request());

    expect($result['added'])->toBe(1)->and($result['more'])->toBeFalse()->and($result['rows'])->toHaveCount(1)
        ->and($result['rows'][0]['error'])->toBe('Отказ');
});

it('shows in the preview the price the cart takes (QO-05)', function (): void {
    $group = CustomerGroup::factory()->create(['default_discount_percent' => '0.00']);
    $product = sellable(['sku' => 'PRICE-1', 'stock_qty' => 100]);
    gpTier($product, $group, 1, '750.00');
    gpTier($product, $group, 5, '700.00');
    quickCustomer(['customer_group_id' => $group->id]);
    $price = quickPreview('PRICE-1 5')->lines[0]->price;

    quickAdd(quickParsed('PRICE-1 5'));

    expect($price)->toBe(70000)->and((string) CartItem::query()->value('price_at_add'))->toBe('700.00');
});

it('adds to the cart of a guest by the cookie (QO-01)', function (): void {
    quickOrderOn(['quick_order_guests' => true]);
    $product = sellable(['sku' => 'G-1']);
    $cart = Cart::factory()->create();

    quickAdd(livewireWithCart(QuickOrder::class, $cart)->set('list', 'G-1 2')->call('parse'));

    expect(CartItem::query()->where('cart_id', $cart->id)->where('product_id', $product->id)->value('qty'))->toBe(2);
});

it('checks out a cart of 200 rows within the time of a web request (NF-180)', function (): void {
    quickCustomer();
    $products = quickProducts(200);
    $cart = app(CartService::class)->getOrCreate(request());
    foreach ($products as $product) {
        CartItem::factory()->forProduct($product)->create(['cart_id' => $cart->id, 'qty' => 1]);
    }
    resetFormGuard();
    $form = fillCheckout(Livewire::test(CheckoutForm::class));
    $this->travel(5)->seconds();
    $started = microtime(true);

    $form->call('submit');
    $form->assertHasNoErrors();

    expect(Order::query()->count())->toBe(1)->and(Order::query()->firstOrFail()->items()->count())->toBe(200)
        ->and(microtime(true) - $started)->toBeLessThan(20.0);
});

it('downloads the unfound articles with formulas written as text (QO-05, NF-177)', function (): void {
    quickCustomer();

    $component = quickParsed("=cmd|x 2\n+7\n@A 1\n-1x 4")->call('downloadNotFound');
    $content = base64_decode($component->effects['download']['content']);
    $path = (string) tempnam(sys_get_temp_dir(), 'nf');
    file_put_contents($path, $content);
    $reader = new Reader;
    $reader->open($path);
    $cells = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $cells[] = (string) $row->getCells()[0]->getValue();
        }
    }

    $reader->close();

    expect($component->effects['download']['name'])->toBe('ne-naydeno.xlsx')
        ->and($cells)->toBe(['Артикул', "'=cmd|x", "'+7", "'@A", "'-1x"]);
});

it('adds only through CartService (QO-08, NF-183)', function (): void {
    $files = [
        ...glob(app_path('Services/Cart/QuickOrder*.php')),
        app_path('Livewire/Storefront/QuickOrder.php'),
        app_path('Http/Controllers/Storefront/QuickOrderController.php'),
        app_path('Jobs/ProcessQuickOrderFile.php'),
    ];

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);

        expect($source)->not->toMatch('/\b(CartItem|cart_items\b(?!\.\*))(::|\s*\()/', $file)
            ->not->toContain('new CartItem')
            ->not->toMatch('/->(insert|update|upsert|increment|decrement)\(/', $file);
    }

    expect((string) file_get_contents(app_path('Services/Cart/QuickOrderAdder.php')))->toContain('$this->carts->add(');
});

it('sends the add event of Metrika for what a step put into the cart (AN-06, QO-05)', function (): void {
    quickCustomer();
    $products = quickProducts(2);
    $text = $products->map(fn (Product $p): string => $p->sku.' 2')->implode("\n");

    quickParsed($text)->call('add')->call('addStep')->assertNotDispatched('shop-ec');

    metrika();
    CartItem::query()->delete();

    quickParsed($text)->call('add')->call('addStep')->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload']['action'] === 'add'
        && array_column($params['payload']['products'], 'id') === $products->map(fn (Product $p): string => (string) $p->id)->all()
        && array_column($params['payload']['products'], 'price') === ['10.00', '10.00']
        && array_column($params['payload']['products'], 'quantity') === [2, 2]);
});
