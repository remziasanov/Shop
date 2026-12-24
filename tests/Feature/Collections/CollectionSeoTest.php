<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\Collections;
use App\Services\Seo\IndexableFilterPages;
use App\Settings\AppearanceSettings;
use App\Settings\CatalogSettings;
use App\Support\TelegramMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Cache::flush();
    colEnable();
    attrMigrated();
    $this->category = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
    $this->color = facetAttr('color', attributes: ['index_single_value' => true]);
    $this->red = facetValue($this->color, 'red', 'Красный');
    facetSet($this->category, [$this->color]);

    foreach (range(1, 4) as $i) {
        $product = groupProduct($this->category, 'Товар '.$i, ['brand' => 'A']);
        DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $this->color->id, 'attribute_value_id' => $this->red->id]);
    }

    $settings = app(CatalogSettings::class);
    $settings->seo_single_value_min_products = 1;
    $settings->save();
});

function singleValueRules(): array
{
    return ['categories' => [test()->category->id], 'attributes' => [['attribute_id' => test()->color->id, 'value_ids' => [test()->red->id]]]];
}

function filterPageUrl(): string
{
    return route('catalog.category', 'obuv').'?a[color][0]=red';
}

it('indexes the address without parameters and the pages of the listing (CL-19 а, б)', function (): void {
    Product::factory()->count(30)->inCategory($this->category)->create(['brand' => 'A']);
    $collection = colRules(['brands' => ['A']]);
    $url = route('collections.show', $collection->slug);

    $first = (string) colPage($collection, '?utm_source=x')->getContent();
    $second = (string) colPage($collection, '?page=2')->getContent();

    expect([colRobots($first), colCanonical($first)])->toBe([null, $url])
        ->and([colRobots($second), colCanonical($second)])->toBe([null, $url.'?page=2']);
});

it('gives noindex,follow with the collection as canonical for any filter or sort (CL-19 в)', function (string $query): void {
    $collection = colRules(['brands' => ['A']], ['filter_category_id' => test()->category->id]);
    $html = (string) colPage($collection, $query)->assertOk()->getContent();

    expect(colRobots($html))->toBe('noindex,follow')
        ->and(colCanonical($html))->toBe(route('collections.show', $collection->slug))
        ->and(colJsonLd($html, 'CollectionPage'))->toBe([]);
})->with(['?sort=name', '?price_to=5000', '?in_stock=1', '?a%5Bcolor%5D%5B0%5D=red', '?price_to=1&page=2']);

it('gives noindex below the threshold, with the flag and for a collection guests cannot see (CL-19 г, д, е)', function (): void {
    colEnable(['collections_index_min_products' => 10]);
    $few = colRules(['brands' => ['A']]);
    expect(colRobots((string) colPage($few)->getContent()))->toBe('noindex,follow');

    colEnable(['collections_index_min_products' => 1]);
    $flagged = colRules(['brands' => ['A']], ['noindex' => true]);
    expect(colRobots((string) colPage($flagged)->getContent()))->toBe('noindex,follow');

    $group = CustomerGroup::factory()->create();
    $closed = colRules(['brands' => ['A']], ['visible_group_ids' => [$group->id]]);
    gpSignInAs($this, $group);
    expect(colRobots((string) colPage($closed)->assertOk()->getContent()))->toBe('noindex,nofollow');
});

it('points a category duplicate at the category (CL-20 а)', function (): void {
    $collection = colRules(['categories' => [$this->category->id]]);
    $html = (string) colPage($collection)->assertOk()->getContent();

    expect(colRobots($html))->toBe('noindex,follow')
        ->and(colCanonical($html))->toBe(route('catalog.category', 'obuv'))
        ->and(app(Collections::class)->indexable())->toBe([]);
});

it('makes the collection canonical instead of the single-value filter page and returns it when off (CL-20 б, NF-102)', function (): void {
    $collection = colRules(singleValueRules());
    $access = app(CatalogAccess::class)->guest();
    $path = '/catalog/obuv?'.http_build_query(['a' => ['color' => ['red']]]);

    $html = (string) $this->get(filterPageUrl())->assertOk()->getContent();
    expect(colCanonical($html))->toBe(route('collections.show', $collection->slug))
        ->and(app(IndexableFilterPages::class)->pathsFor($this->category, $access))->toBe([])
        ->and(colCanonical((string) colPage($collection)->getContent()))->toBe(route('collections.show', $collection->slug))
        ->and(colRobots((string) colPage($collection)->getContent()))->toBeNull();

    $collection->update(['is_active' => false]);

    expect(colCanonical((string) $this->get(filterPageUrl())->getContent()))->toContain('/catalog/obuv?a')
        ->and(app(IndexableFilterPages::class)->pathsFor($this->category, $access))->toBe([$path]);
});

it('keeps the filter page canonical for a collection that is not indexable (CL-20 б)', function (array $attributes): void {
    colRules(singleValueRules(), $attributes);
    CatalogVersion::bump();

    expect(colCanonical((string) $this->get(filterPageUrl())->getContent()))->toContain('/catalog/obuv?a');
})->with(['noindex flag' => [['noindex' => true]], 'not started' => [['starts_at' => '2099-01-01 00:00:00']]]);

it('runs no query for the filter page lookup while collections are off and one on a cold cache (CL-20)', function (): void {
    colRules(['brands' => ['Z']]);
    $lookups = function (): int {
        $n = 0;
        DB::listen(function ($query) use (&$n): void {
            $n += str_contains($query->sql, '"collections"') || str_contains($query->sql, '`collections`') ? 1 : 0;
        });
        $this->get(filterPageUrl())->assertOk();

        return $n;
    };

    expect($lookups())->toBe(1);
    colEnable(['collections_enabled' => false]);
    Cache::flush();
    expect($lookups())->toBe(0);
});

it('describes an indexable page as a CollectionPage with an ItemList without prices (CL-18)', function (): void {
    $collection = colRules(['brands' => ['A']], ['name' => 'Подарки']);
    $appearance = app(AppearanceSettings::class);
    $appearance->per_page = 2;
    $appearance->save();

    $html = (string) colPage($collection, '?page=2')->assertOk()->getContent();
    $page = colJsonLd($html, 'CollectionPage')[0];

    expect($page['name'])->toBe('Подарки')
        ->and($page['mainEntity']['numberOfItems'])->toBe(4)
        ->and(array_column($page['mainEntity']['itemListElement'], 'position'))->toBe([3, 4])
        ->and(array_keys($page['mainEntity']['itemListElement'][0]))->toBe(['@type', 'position', 'url', 'name'])
        ->and(json_encode($page))->not->toContain('price')
        ->and(colJsonLd($html, 'BreadcrumbList'))->toHaveCount(1);
});

it('gives the Mini App the same page without CollectionPage markup (CL-16)', function (): void {
    $collection = colRules(['brands' => ['A']]);

    $html = (string) $this->withSession([TelegramMode::SESSION_KEY => true])->get(route('collections.show', $collection->slug))->assertOk()->getContent();

    expect($html)->toContain('Товар 1')->and(colJsonLd($html, 'CollectionPage'))->toBe([]);
});

it('lists guest-indexable collections in order for the sitemap (CL-21)', function (): void {
    colRules(['brands' => ['A']], ['sort_order' => 2, 'name' => 'Б']);
    colRules(['brands' => ['A']], ['sort_order' => 1, 'name' => 'А']);
    colRules(['brands' => ['Z']], ['name' => 'Пустая']);
    colRules(['brands' => ['A']], ['noindex' => true]);
    colRules(['categories' => [$this->category->id]]);

    expect(array_map(fn (Collection $c): string => $c->name, app(Collections::class)->indexable()))->toBe(['А', 'Б']);
});

it('takes the current collection when an earlier one with the same rules is outside its period (CL-20, CL-09)', function (array $period): void {
    colRules(singleValueRules(), ['sort_order' => 1] + $period);
    $current = colRules(singleValueRules(), ['sort_order' => 2]);
    CatalogVersion::bump();

    expect(colCanonical((string) $this->get(filterPageUrl())->getContent()))->toBe(route('collections.show', $current->slug))
        ->and(app(IndexableFilterPages::class)->pathsFor($this->category, app(CatalogAccess::class)->guest()))->toBe([]);
})->with(['finished' => [['ends_at' => '2000-01-01 00:00:00']], 'not started' => [['starts_at' => '2099-01-01 00:00:00']]]);
