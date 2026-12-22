<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\SearchSynonym;
use App\Settings\AppearanceSettings;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\DB;

function layoutShoes(int $count = 1): void
{
    foreach (range(1, $count) as $i) {
        Product::factory()->create(['name' => "Кроссовки модель {$i}", 'base_price' => '1000.00', 'sort_order' => $i]);
    }
}

function queriesOf(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('shows the results of the other layout with a line about it, both ways (SR-04)', function (): void {
    layoutShoes();
    Product::factory()->create(['name' => 'Iphone чехол']);

    $this->get(route('search', ['q' => 'rhjccjdrb']))->assertOk()
        ->assertSee('Кроссовки модель 1')
        ->assertSeeText('Показаны результаты по запросу «кроссовки».')
        ->assertSee('exact=1', false);

    $this->get(route('search', ['q' => 'шзрщту']))->assertOk()->assertSee('Iphone чехол')->assertSeeText('Показаны результаты по запросу «iphone».');
});

it('keeps the original query when it finds something (SR-04)', function (): void {
    Product::factory()->create(['name' => 'rhjc набор']);
    layoutShoes();

    $this->get(route('search', ['q' => 'rhjc']))->assertOk()->assertSee('rhjc набор')->assertDontSee('data-search-corrected', false);
});

it('turns the replacement off with exact=1 and with the setting (SR-04, NF-68)', function (): void {
    layoutShoes();

    $this->get(route('search', ['q' => 'rhjccjdrb', 'exact' => 1]))->assertOk()->assertSeeText('ничего не найдено')->assertDontSee('data-search-corrected', false);
    $this->getJson(route('search.suggest', ['q' => 'rhjccjdrb', 'exact' => 1]))->assertJsonPath('items', []);

    $settings = app(CatalogSettings::class);
    $settings->search_layout_fix_enabled = false;
    $settings->save();

    $this->get(route('search', ['q' => 'rhjccjdrb']))->assertOk()->assertSeeText('ничего не найдено')->assertDontSee('data-search-corrected', false);
    $this->getJson(route('search.suggest', ['q' => 'rhjccjdrb']))->assertJsonPath('items', [])->assertJsonPath('corrected', null);
});

it('does not convert a mixed query (SR-04)', function (): void {
    layoutShoes();

    $this->get(route('search', ['q' => 'rhjcсовки']))->assertOk()->assertSeeText('ничего не найдено')->assertDontSee('data-search-corrected', false);
});

it('applies synonyms to the converted query (SR-03, SR-04)', function (): void {
    SearchSynonym::factory()->create(['words' => ['кеды', 'кроссовки']]);
    layoutShoes();

    // «rtls» is «кеды» typed in the Latin layout.
    $this->get(route('search', ['q' => 'rtls']))->assertOk()->assertSee('Кроссовки модель 1')->assertSeeText('«кеды»');
});

it('keeps the corrected query on page 2 and in the pagination links (SR-04)', function (): void {
    $appearance = app(AppearanceSettings::class);
    $appearance->per_page = 2;
    $appearance->save();
    layoutShoes(3);

    $this->get(route('search', ['q' => 'rhjccjdrb']))->assertOk()->assertSee('q=rhjccjdrb&amp;page=2', false);
    $this->get(route('search', ['q' => 'rhjccjdrb', 'page' => 2]))->assertOk()
        ->assertSee('Кроссовки модель 3')->assertDontSee('Кроссовки модель 1')
        ->assertSee('data-search-corrected', false);
});

it('keeps the corrected query under filters, but not because filters emptied the original (SR-04)', function (): void {
    layoutShoes();
    Product::factory()->create(['name' => 'rhjc набор', 'base_price' => '10.00']);

    $this->get(route('search', ['q' => 'rhjccjdrb', 'price_from' => '500']))->assertSee('Кроссовки модель 1')->assertSee('data-search-corrected', false);
    $this->get(route('search', ['q' => 'rhjccjdrb', 'price_from' => '5000']))->assertSee('data-search-corrected', false)->assertDontSee('Кроссовки модель 1');
    $this->get(route('search', ['q' => 'rhjc', 'price_from' => '5000']))->assertDontSee('data-search-corrected', false);
});

it('gives suggestions of the other layout with the corrected field (SR-04)', function (): void {
    layoutShoes();

    $this->getJson(route('search.suggest', ['q' => 'rhjccjdrb']))->assertOk()
        ->assertJsonPath('corrected', 'кроссовки')
        ->assertJsonPath('items.0.name', 'Кроссовки модель 1');

    $this->getJson(route('search.suggest', ['q' => 'кроссовки']))->assertOk()->assertJsonPath('corrected', null);
});

it('adds at most 2 queries for the layout fix on the page and 1 in suggestions (SR-04, NF-67)', function (string $route, int $allowed): void {
    layoutShoes(3);
    // Warm the caches and settings.
    $this->get(route($route, ['q' => 'rhjccjdrb']))->assertOk();

    $direct = queriesOf(fn () => $this->get(route($route, ['q' => 'кроссовки']))->assertOk());
    $corrected = queriesOf(fn () => $this->get(route($route, ['q' => 'rhjccjdrb']))->assertOk());

    expect($corrected - $direct)->toBeLessThanOrEqual($allowed)
        ->and($corrected)->toBeLessThanOrEqual(30);
})->with([['search', 2], ['search.suggest', 1]]);
