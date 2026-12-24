<?php

declare(strict_types=1);

use App\Enums\CatalogSort;
use App\Enums\PriceDisplayMode;
use App\Enums\StorefrontSection;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\CollectionCounts;
use App\Services\Pricing\GroupPriceRecalculator;
use App\Settings\SalesSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Cache::flush();
    colEnable();
    $this->category = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
});

function colProduct(Category $category, string $name, array $attributes = []): Product
{
    return groupProduct($category, $name, $attributes);
}

it('answers 404 and runs no query on the collection tables while collections are off (CL-01)', function (): void {
    colEnable(['collections_enabled' => false]);
    $collection = colRules(['brands' => ['X']]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->get('/collections')->assertNotFound();
    colPage($collection)->assertNotFound();
    $this->get(route('catalog.category', 'obuv'))->assertOk();

    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'collection')))->toBe([]);
});

it('selects by categories with their subcategories and by brands, AND-ed (CL-04)', function (): void {
    $child = Category::factory()->childOf($this->category)->create();
    $other = Category::factory()->create();
    colProduct($this->category, 'Корень', ['brand' => 'A']);
    colProduct($child, 'Вложенный', ['brand' => 'A']);
    colProduct($child, 'Чужой бренд', ['brand' => 'B']);
    colProduct($other, 'Чужая категория', ['brand' => 'A']);
    colProduct($this->category, 'Выключен', ['brand' => 'A', 'is_active' => false]);
    $names = ['Корень', 'Вложенный', 'Чужой бренд', 'Чужая категория', 'Выключен'];

    expect(colListed(colRules(['categories' => [$this->category->id], 'brands' => ['A']]), $names))->toEqualCanonicalizing(['Корень', 'Вложенный']);
});

it('selects by up to three list characteristics, values OR-ed (CL-04)', function (): void {
    attrMigrated();
    $color = facetAttr('color');
    $size = facetAttr('size');
    [$red, $blue, $green] = [facetValue($color, 'red'), facetValue($color, 'blue'), facetValue($color, 'green')];
    $big = facetValue($size, 'big');

    foreach ([['Красный большой', $red, $big], ['Синий большой', $blue, $big], ['Зелёный большой', $green, $big], ['Красный малый', $red, null]] as [$name, $value, $sizeValue]) {
        $product = colProduct($this->category, $name);
        DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $value->id]);

        if ($sizeValue !== null) {
            DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $size->id, 'attribute_value_id' => $sizeValue->id]);
        }
    }

    $collection = colRules(['attributes' => [['attribute_id' => $color->id, 'value_ids' => [$red->id, $blue->id]], ['attribute_id' => $size->id, 'value_ids' => [$big->id]]]]);

    expect(colListed($collection, ['Красный большой', 'Синий большой', 'Зелёный большой', 'Красный малый']))->toEqualCanonicalizing(['Красный большой', 'Синий большой']);
});

it('selects by price range with the bounds, variant cards and hidden prices (CL-04, CL-05)', function (): void {
    colProduct($this->category, 'Дешёвый', ['base_price' => '999.99']);
    colProduct($this->category, 'На нижней', ['base_price' => '1000.00']);
    colProduct($this->category, 'На верхней', ['base_price' => '3000.00']);
    colProduct($this->category, 'Дорогой', ['base_price' => '3000.01']);
    colProduct($this->category, 'По запросу', ['base_price' => '2000.00', 'price_on_request' => true]);
    $variants = colProduct($this->category, 'С модификациями', ['base_price' => '500.00', 'has_variants' => true]);
    ProductVariant::factory()->create(['product_id' => $variants->id, 'base_price' => '500.00']);
    ProductVariant::factory()->create(['product_id' => $variants->id, 'base_price' => '2000.00']);
    $names = ['Дешёвый', 'На нижней', 'На верхней', 'Дорогой', 'По запросу', 'С модификациями'];

    expect(colListed(colRules(['price_from' => 100000, 'price_to' => 300000]), $names))->toEqualCanonicalizing(['На нижней', 'На верхней', 'С модификациями']);
});

it('selects by labels, stock and the age of the product (CL-04)', function (): void {
    Carbon::setTestNow('2026-12-24 12:00:00');
    colProduct($this->category, 'Хит', ['is_featured' => true]);
    colProduct($this->category, 'Новинка', ['is_new' => true]);
    colProduct($this->category, 'Обычный');
    colProduct($this->category, 'Нет в наличии', ['is_featured' => true, 'stock_qty' => 0]);
    colProduct($this->category, 'Старый', ['is_featured' => true, 'created_at' => now()->subDays(11)]);
    colProduct($this->category, 'Ровно десять', ['is_featured' => true, 'created_at' => now()->subDays(10)]);
    $names = ['Хит', 'Новинка', 'Обычный', 'Нет в наличии', 'Старый', 'Ровно десять'];

    expect(colListed(colRules(['flags' => ['hit', 'new'], 'new_days' => 10]), $names))->toEqualCanonicalizing(['Хит', 'Новинка', 'Нет в наличии', 'Ровно десять'])
        ->and(colListed(colRules(['flags' => ['hit'], 'new_days' => 10, 'in_stock' => true]), $names))->toEqualCanonicalizing(['Хит', 'Ровно десять']);

    $sales = app(SalesSettings::class);
    $sales->stock_tracking = false;
    $sales->save();
    CatalogVersion::bump();

    expect(colListed(colRules(['flags' => ['hit'], 'in_stock' => true]), $names))->toContain('Нет в наличии');
});

it('takes «со скидкой» from the old price of the viewer group only (CL-05)', function (): void {
    $wholesale = CustomerGroup::factory()->discount(10)->showRetailPrice()->create();
    colProduct($this->category, 'Со старой ценой', ['compare_at_price' => '1500.00']);
    colProduct($this->category, 'Без скидки');
    $collection = colRules(['discounted' => true]);
    // The wholesale group has its own price above the old retail one: for it there is nothing struck through.
    gpTier(Product::query()->where('name', 'Со старой ценой')->firstOrFail(), $wholesale, 1, '1600.00');
    app(GroupPriceRecalculator::class)->recalculate(Product::query()->pluck('id')->all());
    CatalogVersion::bump();

    expect(colListed($collection, ['Со старой ценой', 'Без скидки']))->toBe(['Со старой ценой']);

    $counts = app(CollectionCounts::class)->for([$collection], app(CatalogAccess::class)->for($wholesale->fresh()));
    expect($counts[$collection->id])->toBe(0);
});

it('answers 404 to a group lacking a section a condition needs, never dropping the condition (CL-06)', function (array $rules, array $guest): void {
    colProduct($this->category, 'Товар', ['is_featured' => true, 'brand' => 'A', 'compare_at_price' => '2000.00']);
    $collection = colRules($rules);
    colPage($collection)->assertOk();

    configureGuest($guest);

    colPage($collection)->assertNotFound();
})->with([
    'labels' => [['flags' => ['hit']], ['visible_sections' => [StorefrontSection::Catalog->value, StorefrontSection::Brands->value, StorefrontSection::Promotions->value]]],
    'discounts' => [['discounted' => true], ['visible_sections' => [StorefrontSection::Catalog->value]]],
    'brands' => [['brands' => ['A']], ['visible_sections' => [StorefrontSection::Catalog->value]]],
    'price' => [['price_from' => 100], ['price_display' => PriceDisplayMode::Request]],
]);

it('is shown to the chosen groups only (CL-02, CG-10)', function (): void {
    colProduct($this->category, 'Товар');
    $collection = colRules(['categories' => [$this->category->id], 'new_days' => 30], ['visible_group_ids' => [CustomerGroup::factory()->create()->id]]);

    colPage($collection)->assertNotFound();
});

it('opens only inside its period (CL-09)', function (): void {
    Carbon::setTestNow('2026-12-24 12:00:00');
    colProduct($this->category, 'Товар');
    $collection = colRules(['new_days' => 30], ['starts_at' => '2026-12-25 00:00:00', 'ends_at' => '2026-12-31 00:00:00']);

    colPage($collection)->assertNotFound();
    Carbon::setTestNow('2026-12-25 00:00:00');
    colPage($collection)->assertOk();
    Carbon::setTestNow('2026-12-31 00:00:01');
    colPage($collection)->assertNotFound();
});

it('keeps the manual order, hides switched-off products and lets the visitor sort (CL-03, CL-11)', function (): void {
    $a = colProduct($this->category, 'Альфа', ['base_price' => '300.00']);
    $b = colProduct($this->category, 'Бета', ['base_price' => '100.00']);
    $c = colProduct($this->category, 'Гамма', ['base_price' => '200.00']);
    $off = colProduct($this->category, 'Выключенный', ['is_active' => false]);
    $collection = colManual([$c->id, $off->id, $a->id, $b->id], ['default_sort' => 'manual']);
    $names = ['Альфа', 'Бета', 'Гамма', 'Выключенный'];

    expect(colListed($collection, $names))->toBe(['Гамма', 'Альфа', 'Бета'])
        ->and(colListed($collection, $names, '?sort='.CatalogSort::PriceAsc->value))->toBe(['Бета', 'Гамма', 'Альфа']);

    $collection->update(['default_sort' => CatalogSort::PriceDesc->value]);
    expect(colListed($collection, $names))->toBe(['Альфа', 'Гамма', 'Бета']);
});

it('removes a force-deleted product from the list (CL-03)', function (): void {
    $product = colProduct($this->category, 'Товар');
    $collection = colManual([$product->id]);

    $product->forceDelete();

    expect(DB::table('collection_products')->where('collection_id', $collection->id)->count())->toBe(0);
});

it('narrows with the built-in filters and hides the ones the rules fix (CL-12)', function (): void {
    colProduct($this->category, 'Дорогой', ['brand' => 'A', 'base_price' => '5000.00', 'is_featured' => true]);
    colProduct($this->category, 'Дешёвый', ['brand' => 'A', 'base_price' => '100.00', 'is_featured' => true]);
    $collection = colRules(['brands' => ['A'], 'flags' => ['hit'], 'in_stock' => true]);
    $html = (string) colPage($collection)->assertOk()->getContent();

    expect($html)->not->toContain('name="brands[]"')
        ->and($html)->not->toContain('name="in_stock"')
        ->and($html)->not->toContain('value="hit" ')
        ->and(colListed($collection, ['Дорогой', 'Дешёвый'], '?price_to=1000'))->toBe(['Дешёвый'])
        // A hidden filter given by hand still only narrows.
        ->and(colListed($collection, ['Дорогой', 'Дешёвый'], '?brands[]=Z'))->toBe([]);
});

it('counts the characteristic facets inside the collection and caches them apart from the category (CL-12)', function (): void {
    attrMigrated();
    $color = facetAttr('color');
    [$red, $blue] = [facetValue($color, 'red', 'Красный'), facetValue($color, 'blue', 'Синий')];
    facetSet($this->category, [$color]);

    foreach ([['Хит красный', $red, true], ['Красный', $red, false], ['Синий', $blue, false]] as [$name, $value, $hit]) {
        $product = colProduct($this->category, $name, ['is_featured' => $hit]);
        DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $value->id]);
    }

    $collection = colRules(['flags' => ['hit']], ['filter_category_id' => $this->category->id]);
    $facet = fn (string $url): array => collect($this->get($url)->assertOk()->viewData('facets'))->firstOrFail()->values;

    $inCategory = $facet(route('catalog.category', 'obuv'));
    $inCollection = $facet(route('collections.show', $collection->slug));

    expect(collect($inCategory)->pluck('count', 'slug')->all())->toBe(['red' => 2, 'blue' => 1])
        ->and(collect($inCollection)->pluck('count', 'slug')->all())->toBe(['red' => 1]);

    // Both are cached now, each under its own key.
    expect(collect($facet(route('catalog.category', 'obuv')))->pluck('count', 'slug')->all())->toBe(['red' => 2, 'blue' => 1])
        ->and(colListed($collection, ['Хит красный', 'Красный'], '?a[color][]=blue'))->toBe([]);

    // FL-07: a raw query goes to the normalized one.
    colPage($collection, '?a[color][]=red&a[color][]=red')->assertStatus(301);
});

it('hides the facet of a characteristic the rules fix to one value (CL-12)', function (): void {
    attrMigrated();
    $color = facetAttr('color');
    $red = facetValue($color, 'red');
    facetSet($this->category, [$color]);
    $product = colProduct($this->category, 'Красный');
    DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $red->id]);
    $collection = colRules(['attributes' => [['attribute_id' => $color->id, 'value_ids' => [$red->id]]]], ['filter_category_id' => $this->category->id]);

    expect(colPage($collection)->assertOk()->viewData('facets'))->toBe([]);
});

it('keeps the built-in filters only without «Фильтры как в категории» (CL-12)', function (): void {
    colProduct($this->category, 'Товар');

    expect(colPage(colRules(['new_days' => 3]))->assertOk()->viewData('facets'))->toBe([]);
});

it('paginates and names the page (CL-13, CL-17)', function (): void {
    Product::factory()->count(30)->inCategory($this->category)->create();
    $collection = colRules(['categories' => [$this->category->id], 'new_days' => 30], ['name' => 'Подарки']);

    $second = colPage($collection, '?page=2')->assertOk();

    expect($second->viewData('paginator')->count())->toBe(6)
        ->and((string) $second->getContent())->toContain('<title>Подарки — ')
        ->and((string) $second->getContent())->toContain('страница 2');
});

it('answers 200 with noindex and a catalog link when the collection is empty (CL-14)', function (): void {
    $collection = colRules(['brands' => ['Нет такого']]);
    $html = (string) colPage($collection)->assertOk()->getContent();

    expect($html)->toContain('В подборке пока нет товаров')
        ->and($html)->toContain(route('catalog.index'))
        ->and(colRobots($html))->toBe('noindex,follow');
});

it('lists only available non-empty collections of the list, in order (CL-15)', function (): void {
    colProduct($this->category, 'Товар', ['brand' => 'A']);
    colRules(['brands' => ['A']], ['name' => 'Вторая', 'sort_order' => 2]);
    colRules(['brands' => ['A']], ['name' => 'Первая', 'sort_order' => 1]);
    colRules(['brands' => ['Z']], ['name' => 'Пустая']);
    colRules(['brands' => ['A']], ['name' => 'Скрытая из списка', 'in_index' => false]);
    Collection::factory()->create(['name' => 'Выключенная']);
    colRules(['brands' => ['A']], ['name' => 'Будущая', 'starts_at' => now()->addDay()]);

    $response = $this->get('/collections')->assertOk();

    expect(array_column($response->viewData('tiles'), 'name'))->toBe(['Первая', 'Вторая'])
        ->and(array_column($response->viewData('tiles'), 'count'))->toBe([1, 1]);
});

it('answers 404 for an empty list or a switched-off list page (CL-15)', function (): void {
    $this->get('/collections')->assertNotFound();

    colProduct($this->category, 'Товар', ['brand' => 'A']);
    colRules(['brands' => ['A']]);
    CatalogVersion::bump();
    $this->get('/collections')->assertOk();

    colEnable(['collections_index_enabled' => false]);
    $this->get('/collections')->assertNotFound();
});

it('computes the numbers of a list in one query per hundred collections on a cold cache (CL-08)', function (): void {
    colProduct($this->category, 'Товар', ['brand' => 'A']);

    foreach (range(1, 105) as $i) {
        colRules(['brands' => ['A']], ['name' => 'Подборка '.$i, 'slug' => 'p-'.$i, 'sort_order' => $i]);
    }

    CatalogVersion::bump();
    $unions = 0;
    $queries = 0;
    DB::listen(function ($query) use (&$unions, &$queries): void {
        $queries++;
        $unions += str_contains($query->sql, 'as collection_id') ? 1 : 0;
    });

    $response = $this->get('/collections')->assertOk();

    expect($unions)->toBe(2)
        ->and($queries)->toBeLessThanOrEqual(30)
        ->and($response->viewData('paginator')->total())->toBe(105)
        ->and($response->viewData('tiles'))->toHaveCount(24);

    $unions = 0;
    $this->get('/collections')->assertOk();
    expect($unions)->toBe(0);
});

it('stays within the budget of the category page plus three queries, plus one when warm (NF-100)', function (): void {
    attrMigrated();
    $color = facetAttr('color');
    $red = facetValue($color, 'red');
    facetSet($this->category, [$color]);

    foreach (range(1, 8) as $i) {
        $product = colProduct($this->category, 'Товар '.$i, ['brand' => 'A']);
        DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $red->id]);
    }

    $collection = colRules(['categories' => [$this->category->id], 'brands' => ['A']], ['filter_category_id' => $this->category->id]);
    $count = function (string $url): int {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $warm = function (string $url): int {
        $this->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $category = route('catalog.category', 'obuv').'?price_to=100000';
    $url = route('collections.show', $collection->slug).'?price_to=100000';

    // Request-independent memos of the container (settings) are filled first, so both pages are measured alike.
    $this->get($category)->assertOk();
    $this->get($url)->assertOk();

    expect($count($url))->toBeLessThanOrEqual($count($category) + 3)
        ->and($warm($url))->toBeLessThanOrEqual($warm($category) + 1)
        ->and($count($url))->toBeLessThanOrEqual(30);
});
