<?php

declare(strict_types=1);

use App\Enums\CategoryAccessMode;
use App\Enums\GroupStockDisplay;
use App\Enums\PriceDisplayMode;
use App\Enums\QuickOrderLineStatus;
use App\Enums\SalesMode;
use App\Enums\StockDisplay;
use App\Enums\StorefrontSection;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Cart\QuickOrderParser;
use App\Services\Cart\QuickOrderResolver;
use App\Services\Cart\QuickOrderSuggestions;
use Illuminate\Support\Facades\DB;

/*
 * QO-02, QO-04, QO-05: what is found, what the prices are and what needs attention.
 */

require_once __DIR__.'/../../../Support/variant_storefront.php';

beforeEach(function (): void {
    quickOrderOn();
    sales(['stock_display' => StockDisplay::Exact, 'stock_tracking' => true, 'allow_backorder' => false]);
});

it('finds products and variants without regard to case and spaces (QO-04)', function (): void {
    quickCustomer();
    sellable(['sku' => 'MUG-1', 'name' => 'Кружка']);
    ['card' => $card] = vsShirt();
    $variant = $card->variants()->orderBy('id')->firstOrFail();

    $preview = quickPreview("  mug-1  2\n".mb_strtolower($variant->sku)." 1\nNOPE 3");
    [$mug, $shirt, $none] = $preview->lines;

    expect($mug->status)->toBe(QuickOrderLineStatus::Ready)->and($mug->qty)->toBe(2)->and($mug->sum)->toBe(200000)
        ->and($shirt->status)->toBe(QuickOrderLineStatus::Ready)->and($shirt->variantId)->toBe($variant->id)
        ->and($shirt->variantLabel)->not->toBeEmpty()
        ->and($none->status)->toBe(QuickOrderLineStatus::NotFound)->and($none->notes)->toBe(['Не найден'])
        ->and($preview->found())->toBe(2)->and($preview->total())->toBe(200000 + $shirt->sum);
});

it('asks to choose a variant for the article of a card with variants and of a bundle with a choice (QO-04)', function (): void {
    ['card' => $card] = vsShirt();
    ['bundle' => $bundle] = choiceSet();
    quickCustomer();

    $lines = quickPreview($card->sku." 1\n".$bundle->sku.' 1')->lines;

    expect($lines)->toHaveCount(2)
        ->each(fn ($line) => $line->status->toBe(QuickOrderLineStatus::Attention)
            ->notes->toBe(['Выберите модификацию на странице товара'])
            ->url->not->toBeNull());
});

it('adds an ordinary bundle (QO-04)', function (): void {
    bundlesOn();
    ['bundle' => $bundle] = coffeeSet();
    quickCustomer();

    $line = quickPreview($bundle->sku.' 1')->lines[0];

    expect($line->status)->toBe(QuickOrderLineStatus::Ready)->and($line->price)->toBeGreaterThan(0);
});

it('cannot tell a closed, hidden or switched off article from an unknown one (QO-04, D-409)', function (): void {
    $closed = Category::factory()->create();
    $group = CustomerGroup::factory()->create(['category_access_mode' => CategoryAccessMode::AllExcept]);
    $group->categories()->attach($closed->id);
    Product::factory()->inCategory($closed)->create(['sku' => 'CLOSED-1']);
    sellable(['sku' => 'OFF-1', 'is_active' => false]);
    Product::factory()->inCategory(Category::factory()->create(['is_active' => false]))->create(['sku' => 'HIDDEN-1']);
    ['card' => $card] = vsShirt();
    $card->update(['category_id' => $closed->id]);
    $variant = $card->variants()->orderBy('id')->firstOrFail()->sku;
    quickCustomer(['customer_group_id' => $group->id]);
    $skus = ['CLOSED-1', 'OFF-1', 'HIDDEN-1', $card->sku, $variant, 'MISSING-1'];

    $lines = quickPreview(implode("\n", $skus))->lines;
    $shape = fn ($line): array => [$line->status, $line->name, $line->url, $line->price, $line->availability, $line->notes, $line->editable];

    expect(array_unique(array_map(fn ($line): string => json_encode($shape($line)), $lines)))->toHaveCount(1)
        ->and($lines[0]->status)->toBe(QuickOrderLineStatus::NotFound);

    // The same work is done for each, so timing tells nothing either.
    quickPreview('MISSING-1');
    $counts = [];

    foreach ($skus as $sku) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        quickPreview($sku);
        $counts[$sku] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect(array_unique($counts))->toHaveCount(1);
});

it('finds nothing for a group without the catalog section (QO-04)', function (): void {
    $group = CustomerGroup::factory()->create(['visible_sections' => array_values(array_filter(StorefrontSection::defaults(), fn ($s): bool => $s !== StorefrontSection::Catalog->value))]);
    sellable(['sku' => 'SEC-1']);
    quickCustomer(['customer_group_id' => $group->id]);

    expect(quickPreview('SEC-1')->lines[0]->status)->toBe(QuickOrderLineStatus::NotFound)
        ->and(app(QuickOrderSuggestions::class)->for('SEC'))->toBe([]);
});

it('shows the price of the viewer\'s group and of the tier of the cart row (QO-05)', function (): void {
    $group = CustomerGroup::factory()->create();
    $product = sellable(['sku' => 'TIER-1', 'stock_qty' => 100]);
    gpTier($product, $group, 1, '900.00');
    gpTier($product, $group, 10, '800.00');
    quickCustomer(['customer_group_id' => $group->id]);

    expect(quickPreview('TIER-1 2')->lines[0]->price)->toBe(90000)
        ->and(quickPreview('TIER-1 10')->lines[0]->price)->toBe(80000)
        ->and(quickPreview('TIER-1 10')->lines[0]->sum)->toBe(800000);

    $carts = app(CartService::class);
    $item = $carts->add($carts->getOrCreate(request()), $product, 8);

    // 8 in the cart and 2 more reach the tier, as the cart will price the row.
    $line = quickPreview('TIER-1 2')->lines[0];
    expect($line->price)->toBe(80000);
    $added = $carts->add($carts->getOrCreate(request()), $product, 2);
    expect($added->qty)->toBe(10)->and($item->id)->toBe($added->id);
});

it('hides prices from a group that sees none (CG-06)', function (): void {
    $group = CustomerGroup::factory()->create(['price_display' => PriceDisplayMode::Request]);
    sellable(['sku' => 'NP-1']);
    quickCustomer(['customer_group_id' => $group->id]);

    $preview = quickPreview('NP-1 2');

    expect($preview->showsPrices)->toBeFalse()->and($preview->lines[0]->price)->toBeNull()->and($preview->total())->toBe(0);
});

it('brings the quantity to the limits with a note (QO-04)', function (): void {
    quickCustomer();
    sellable(['sku' => 'Q-1', 'stock_qty' => null]);

    $zero = quickPreview('Q-1 0')->lines[0];
    $huge = quickPreview('Q-1 5000')->lines[0];

    expect($zero->qty)->toBe(1)->and($zero->notes)->toBe(['Количество изменено до 1'])
        ->and($huge->qty)->toBe(999)->and($huge->notes)->toBe(['Количество изменено до 999']);
});

it('offers what is available and names the number only for an exact stock display (QO-04)', function (): void {
    quickCustomer();
    sellable(['sku' => 'ST-1', 'stock_qty' => 3]);

    $exact = quickPreview('ST-1 10')->lines[0];
    expect($exact->status)->toBe(QuickOrderLineStatus::Ready)->and($exact->qty)->toBe(3)
        ->and($exact->notes)->toBe(['Доступно только 3, количество изменено']);

    sales(['stock_display' => StockDisplay::Presence]);
    $hidden = quickPreview('ST-1 10')->lines[0];
    expect($hidden->status)->toBe(QuickOrderLineStatus::Attention)->and($hidden->notes)->toBe(['Доступно меньше'])
        ->and($hidden->takeAll)->toBeTrue()->and($hidden->qty)->toBe(10)->and($hidden->sum)->toBeNull()
        ->and(implode(' ', [...$hidden->notes, $hidden->availability]))->not->toContain('3');

    $component = quickParsed('ST-1 10')->assertDontSee('Доступно только')->call('takeAll', 0);
    $component->assertSee('Будет добавлено всё, что есть')->assertSee('placeholder="всё"', false);
    quickAdd($component);

    expect(CartItem::query()->sum('qty'))->toEqual(3);
});

it('takes the stock display of the group (CG-27)', function (): void {
    $group = CustomerGroup::factory()->create(['stock_display' => GroupStockDisplay::YesNo]);
    quickCustomer(['customer_group_id' => $group->id]);
    sellable(['sku' => 'ST-2', 'stock_qty' => 3]);

    expect(quickPreview('ST-2 10')->lines[0]->notes)->toBe(['Доступно меньше']);
});

it('says out of stock, not for the cart or «под заказ» as the product page does (QO-04)', function (): void {
    quickCustomer();
    sellable(['sku' => 'OUT-1', 'stock_qty' => 0]);
    sellable(['sku' => 'INQ-1', 'sales_mode' => SalesMode::Inquiry]);

    expect(quickPreview('OUT-1')->lines[0]->notes)->toBe(['Нет в наличии'])
        ->and(quickPreview('INQ-1')->lines[0]->notes)->toBe(['Нельзя добавить в корзину']);

    sales(['allow_backorder' => true, 'stock_display' => StockDisplay::Presence]);
    $line = quickPreview('OUT-1 50')->lines[0];

    expect($line->status)->toBe(QuickOrderLineStatus::Ready)->and($line->qty)->toBe(50)->and($line->availability)->toBe('Под заказ');
});

it('keeps the cart to the set number of rows (QO-05)', function (): void {
    quickOrderOn(['quick_order_cart_lines' => 2]);
    quickCustomer();
    $carts = app(CartService::class);
    $first = sellable(['sku' => 'L-1']);
    $carts->add($carts->getOrCreate(request()), $first);
    sellable(['sku' => 'L-2']);
    sellable(['sku' => 'L-3']);

    $lines = quickPreview("L-1 1\nL-2 1\nL-3 1")->lines;

    expect($lines[0]->status)->toBe(QuickOrderLineStatus::Ready)
        ->and($lines[1]->status)->toBe(QuickOrderLineStatus::Ready)
        ->and($lines[2]->status)->toBe(QuickOrderLineStatus::Attention)
        ->and($lines[2]->notes)->toBe(['В корзине уже 2 позиций — оформите заказ и добавьте остальное следующим']);
});

it('resolves 200 lines with a constant number of queries (QO-02, NF-176)', function (bool $contract, int $limit): void {
    $group = CustomerGroup::factory()->create();
    $category = Category::factory()->create();
    $products = Product::factory()->count(150)->inCategory($category)->create(['stock_qty' => 50]);
    gpTier($products[0], $group, 1, '10.00');
    ['card' => $card] = vsShirt();
    $customer = quickCustomer(['customer_group_id' => $group->id]);

    if ($contract) {
        contractsOn();
        contractList([[$products[2], 1, '5.00'], [$products[3], 5, '4.00']], $customer);
        app(ViewerContext::class)->beginRequest();
    }
    $carts = app(CartService::class);
    $carts->add($carts->getOrCreate(request()), $products[1]);

    $text = $products->map(fn (Product $p): string => $p->sku.' 2')
        ->concat($card->variants()->pluck('sku'))
        ->concat(collect(range(1, 50))->map(fn (int $i): string => "NONE-{$i} 1"))
        ->take(200)->implode("\n");
    $rows = app(QuickOrderParser::class)->text($text);
    // The viewer, the category tree and the settings are warm, as on a running shop.
    app(QuickOrderResolver::class)->resolve(array_slice($rows, 0, 1), request());

    DB::enableQueryLog();
    DB::flushQueryLog();
    $preview = app(QuickOrderResolver::class)->resolve($rows, request());
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($preview->lines)->toHaveCount(count($rows))->and($queries)->toBeLessThanOrEqual($limit)
        ->and($preview->lines[2]->price === 500)->toBe($contract);
})->with([
    'without a price list' => [false, 6],
    // D-416, deviation «QO-02: бюджет запросов»: the one query of the rows of the price list.
    'with a price list' => [true, 7],
]);

it('suggests articles by the search with the access rules; variants are listed one by one (QO-02)', function (): void {
    $closed = Category::factory()->create();
    $group = CustomerGroup::factory()->create(['category_access_mode' => CategoryAccessMode::AllExcept]);
    $group->categories()->attach($closed->id);
    Product::factory()->inCategory($closed)->create(['name' => 'Секретный товар', 'sku' => 'SECRET-1']);
    sellable(['name' => 'Обычный товар', 'sku' => 'OPEN-1']);
    ['card' => $card] = vsShirt(['name' => 'Рубашка товар']);
    quickCustomer(['customer_group_id' => $group->id]);

    $found = array_column(app(QuickOrderSuggestions::class)->for('товар'), 'sku');

    expect($found)->toContain('OPEN-1', $card->variants()->firstOrFail()->sku)->not->toContain('SECRET-1', $card->sku);
});
