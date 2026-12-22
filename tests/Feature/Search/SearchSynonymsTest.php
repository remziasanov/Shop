<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\SearchSynonym;
use App\Services\Search\SearchExpander;
use App\Services\Search\SearchSynonymService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/variant_storefront.php';

/** @param  list<string>  $words */
function synonyms(array $words, bool $active = true): SearchSynonym
{
    return SearchSynonym::factory()->create(['words' => $words, 'is_active' => $active]);
}

/** @return list<string> */
function foundNames(string $term): array
{
    return Product::query()->search($term, synonyms: true)->pluck('name')->sort()->values()->all();
}

it('finds products by any word of a group, both ways (SR-01, SR-03)', function (): void {
    synonyms(['толстовка', 'худи', 'свитшот']);
    Product::factory()->create(['name' => 'Толстовка серая']);
    Product::factory()->create(['name' => 'Худи чёрное']);
    Product::factory()->create(['name' => 'Куртка']);

    foreach (['толстовка', 'худи', 'СВИТШОТ'] as $term) {
        expect(foundNames($term))->toBe(['Толстовка серая', 'Худи чёрное']);
    }

    $this->get(route('search', ['q' => 'худи']))->assertOk()->assertSee('Толстовка серая')->assertDontSee('Куртка');
    $this->getJson(route('search.suggest', ['q' => 'свитшот']))->assertOk()->assertJsonCount(2, 'items');
});

it('keeps «every word must match» when one word has synonyms (SR-03)', function (): void {
    synonyms(['толстовка', 'худи']);
    Product::factory()->create(['name' => 'Толстовка серая']);
    Product::factory()->create(['name' => 'Толстовка белая']);
    Product::factory()->create(['name' => 'Футболка серая']);

    expect(foundNames('худи серая'))->toBe(['Толстовка серая']);
});

it('handles phrase entries, as a substring and as the whole query (SR-03)', function (): void {
    synonyms(['кофе машина', 'кофеварка']);
    Product::factory()->create(['name' => 'Кофеварка Bosch']);
    Product::factory()->create(['name' => 'Профессиональная кофе машина']);

    expect(foundNames('кофеварка'))->toBe(['Кофеварка Bosch', 'Профессиональная кофе машина'])
        ->and(foundNames('кофе машина'))->toBe(['Кофеварка Bosch', 'Профессиональная кофе машина'])
        ->and(foundNames('кофе машина bosch'))->toBe([]);
});

it('ignores a disabled group and follows changes at once (SR-03)', function (): void {
    $group = synonyms(['толстовка', 'худи'], false);
    Product::factory()->create(['name' => 'Толстовка']);

    expect(foundNames('худи'))->toBe([]);

    $group->update(['is_active' => true]);
    expect(foundNames('худи'))->toBe(['Толстовка']);

    $group->delete();
    expect(foundNames('худи'))->toBe([]);
});

it('does not use synonyms outside the storefront search (SR-07)', function (): void {
    synonyms(['толстовка', 'худи']);
    Product::factory()->create(['name' => 'Толстовка']);

    expect(Product::query()->search('худи')->count())->toBe(0);
});

it('never builds more than 24 LIKE conditions (SR-03)', function (): void {
    $words = array_map(fn (int $i): string => "слово{$i}", range(1, 10));
    foreach ($words as $word) {
        synonyms(array_merge([$word], array_map(fn (int $i): string => "{$word}с{$i}", range(1, 9))));
    }
    Product::factory()->create(['name' => implode(' ', $words)]);

    DB::enableQueryLog();
    expect(foundNames(implode(' ', $words)))->toHaveCount(1);
    $sql = collect(DB::getQueryLog())->pluck('query')->first(fn (string $q): bool => str_contains($q, 'search_text'));
    DB::disableQueryLog();

    expect(substr_count($sql, 'like ?'))->toBe(SearchExpander::MAX_CONDITIONS);

    $expression = app(SearchExpander::class)->expand(implode(' ', array_map(fn (int $i): string => "w{$i}", range(1, 40))));
    expect($expression['words'])->toHaveCount(SearchExpander::MAX_CONDITIONS);
});

it('escapes % and _ in synonyms (SR-03, SR-08)', function (): void {
    synonyms(['скидка', '100%', 'a_b']);
    Product::factory()->create(['name' => 'Товар 100% хлопок']);
    Product::factory()->create(['name' => 'Товар 1000 штук']);
    Product::factory()->create(['name' => 'Деталь a_b']);
    Product::factory()->create(['name' => 'Деталь axb']);

    expect(foundNames('скидка'))->toBe(['Деталь a_b', 'Товар 100% хлопок']);
});

it('keeps the exact article first and does not expand variant articles (SR-03, VR-21)', function (): void {
    synonyms(['ab-100', 'лампа']);
    Product::factory()->create(['name' => 'Лампа настольная', 'sku' => 'ZZ-1']);
    Product::factory()->create(['name' => 'Крепёж', 'sku' => 'AB-100']);

    $html = $this->get(route('search', ['q' => 'ab-100']))->assertOk()->getContent();
    expect(strpos($html, '>Крепёж</a>'))->toBeLessThan(strpos($html, '>Лампа настольная</a>'));

    $shirt = vsShirt();
    synonyms(['ts-red-s', 'крепеж']);
    $html = $this->get(route('search', ['q' => 'TS-RED-S']))->assertOk()->getContent();
    expect($html)->toContain('?variant='.$shirt['redS']->id)
        ->and(strpos($html, '>Футболка</a>'))->toBeLessThan(strpos($html, '>Крепёж</a>'));
});

it('does not find products of hidden categories through a synonym (SR-07)', function (): void {
    synonyms(['толстовка', 'худи']);
    Product::factory()->inCategory(Category::factory()->inactive()->create())->create(['name' => 'Толстовка тайная']);

    $this->get(route('search', ['q' => 'худи']))->assertOk()->assertDontSee('Толстовка тайная');
});

it('costs no query once the synonym map is cached (NF-67)', function (): void {
    synonyms(['толстовка', 'худи']);
    Product::factory()->create(['name' => 'Толстовка']);
    app(SearchExpander::class)->map();

    DB::enableQueryLog();
    app(SearchExpander::class)->expand('худи');
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();

    foreach (['search', 'search.suggest'] as $route) {
        $this->get(route($route, ['q' => 'толстовка']))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route($route, ['q' => 'худи']))->assertOk();
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        expect($log->filter(fn (string $q): bool => str_contains($q, 'search_synonyms')))->toBeEmpty()
            ->and($log->count())->toBeLessThanOrEqual(30);
    }
});

it('validates the entries of a group (SR-01)', function (array $words): void {
    expect(app(SearchSynonymService::class)->error($words))->not->toBeNull();
})->with([
    'one entry' => [['худи']],
    'duplicates only' => [['Худи', 'худи']],
    'eleven entries' => [array_map(fn (int $i): string => "слово{$i}", range(1, 11))],
    'too short' => [['худи', 'я']],
    'too long' => [['худи', str_repeat('а', 41)]],
    'four words' => [['худи', 'раз два три четыре']],
]);

it('allows a word in one group only and at most 300 groups (SR-01, SR-08)', function (): void {
    $service = app(SearchSynonymService::class);
    $first = $service->save(null, ['words' => ['Ёлка ', 'Ель']]);

    expect($first->words)->toBe(['елка', 'ель'])
        ->and($service->error(['ель', 'сосна']))->toContain('ель')
        ->and($service->error(['ёлка', 'сосна'], $first))->toBeNull()
        ->and(fn () => $service->save(null, ['words' => ['ЕЛКА', 'сосна']]))->toThrow(ValidationException::class);

    SearchSynonym::factory()->count(SearchSynonymService::MAX_GROUPS - 1)->create();

    expect($service->error(['новое', 'слово']))->not->toBeNull()
        ->and($service->error(['елка', 'сосна'], $first))->toBeNull();
});

it('is closed to a group without the search section (SR-07, CG-13)', function (): void {
    synonyms(['толстовка', 'худи']);
    Product::factory()->create(['name' => 'Толстовка']);
    configureGuest(['visible_sections' => []]);

    $this->getJson(route('search.suggest', ['q' => 'худи']))->assertOk()->assertExactJson(['items' => []]);
});
