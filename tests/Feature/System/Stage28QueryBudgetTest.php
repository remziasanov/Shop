<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';

use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * NF-100 (NF-02, NF-67): the pages of stage 28 with both features on, cold and warm. The counts with the features off
 * are kept by Stage28FoundationTest.
 */
beforeEach(function (): void {
    Cache::flush();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    enableBlog();
    colEnable();
    $this->category = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
    $this->products = collect(range(1, 12))->map(fn (int $i) => groupProduct($this->category, 'Товар '.$i, ['brand' => 'A', 'stock_qty' => 5]));
});

/** @return list<string> the SQL of one GET */
function s28Queries(string $url): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get($url)->assertOk();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

/** @return array<string, mixed> */
function s28Blocks(array $productIds): array
{
    return [
        homeBlock('products', ['source' => 'manual', 'product_ids' => $productIds, 'limit' => 8]),
        homeBlock('faq', ['title' => 'Вопросы', 'json_ld' => true, 'items' => [['question' => 'Да?', 'answer' => '<p>Да.</p>']]]),
    ];
}

/** @param  list<string>  $queries */
function s28BlogQueries(array $queries): array
{
    return array_values(preg_grep('/["`]blog_(posts|rubrics)["`]/', $queries));
}

it('keeps the blog list, an article with blocks and RSS within budget, cold and warm (NF-100)', function (): void {
    $rubric = BlogRubric::factory()->create(['slug' => 'sovety']);

    foreach (range(1, 15) as $i) {
        article(['rubric_id' => $rubric->id, 'slug' => 'n-'.$i]);
    }

    article(['slug' => 'glavnaya', 'rubric_id' => $rubric->id, 'blocks' => s28Blocks($this->products->take(8)->pluck('id')->all())]);

    foreach ([['/blog', 4], ['/blog/rubric/sovety', 4]] as [$url, $limit]) {
        $cold = s28Queries($url);
        $warm = s28Queries($url);

        expect(count($cold))->toBeLessThanOrEqual(30)
            ->and(count(s28BlogQueries($cold)))->toBeLessThanOrEqual($limit)
            ->and(s28BlogQueries($warm))->toBe([]);
    }

    $cold = s28Queries('/blog/glavnaya');
    $warm = s28Queries('/blog/glavnaya');
    // One query for the article with its rubric, up to two more for «Читайте также» on a cold cache.
    expect(count($cold))->toBeLessThanOrEqual(30)
        ->and(count(s28BlogQueries($cold)))->toBeLessThanOrEqual(3)
        ->and(count(s28BlogQueries($warm)))->toBe(1);

    Cache::flush();
    expect(count(s28BlogQueries(s28Queries('/blog/rss.xml'))))->toBeLessThanOrEqual(2)
        ->and(s28BlogQueries(s28Queries('/blog/rss.xml')))->toBe([]);
});

it('keeps /collections and a collection page within budget, cold and warm (NF-100)', function (): void {
    foreach (range(1, 8) as $i) {
        colRules(['brands' => ['A'], 'price_to' => 10_000_000 + $i], ['slug' => 'p-'.$i]);
    }

    $first = colRules(['brands' => ['A'], 'categories' => [$this->category->id], 'in_stock' => true], ['slug' => 'glavnaya', 'filter_category_id' => $this->category->id]);

    $cold = count(s28Queries('/collections'));
    $warm = count(s28Queries('/collections'));
    expect($cold)->toBeLessThanOrEqual(30)->and($warm)->toBeLessThanOrEqual($cold);

    $category = '/catalog/obuv?brand%5B0%5D=A&in_stock=1';
    Cache::flush();
    $categoryCold = count(s28Queries($category));
    $categoryWarm = count(s28Queries($category));
    Cache::flush();
    $url = route('collections.show', $first->slug);
    $pageCold = count(s28Queries($url));
    $pageWarm = count(s28Queries($url));

    expect($pageCold)->toBeLessThanOrEqual(30)
        ->and($pageCold)->toBeLessThanOrEqual($categoryCold + 3)
        ->and($pageWarm)->toBeLessThanOrEqual($categoryWarm + 1);
});

it('keeps a page and a category with blocks within budget, cold and warm (NF-100)', function (): void {
    $ids = $this->products->take(8)->pluck('id')->all();
    Page::factory()->create(['slug' => 'bloki', 'blocks' => s28Blocks($ids)]);
    $this->category->update(['blocks_top' => [homeBlock('advantages', ['items' => [['icon' => 'truck', 'title' => 'Т', 'text' => 'т']]])], 'blocks_bottom' => s28Blocks($ids)]);

    foreach (['/page/bloki', '/catalog/obuv'] as $url) {
        Cache::flush();
        $cold = count(s28Queries($url));
        $warm = count(s28Queries($url));

        expect($cold)->toBeLessThanOrEqual(30)->and($warm)->toBeLessThanOrEqual($cold);
    }
});
