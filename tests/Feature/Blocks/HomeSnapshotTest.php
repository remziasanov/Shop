<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Settings\AppearanceSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/home.php';

/**
 * PB-01: the home page is byte-identical to the one of the renderer before stage 28. The fixtures in
 * tests/Fixtures/home-snapshot were recorded against that renderer; run with UPDATE_SNAPSHOTS=1 only when a
 * change of the home markup is intended. Ids are explicit, so the output does not depend on the database driver.
 */
beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-24 12:00:00');
});

function snapshotCatalog(): void
{
    $shoes = Category::factory()->create(['id' => 901, 'name' => 'Обувь', 'slug' => 'obuv', 'sort_order' => 1]);
    Category::factory()->childOf($shoes)->create(['id' => 902, 'name' => 'Кроссовки', 'slug' => 'krossovki']);
    $other = Category::factory()->create(['id' => 903, 'name' => 'Аксессуары', 'slug' => 'aksessuary', 'sort_order' => 2]);

    foreach (range(1, 6) as $i) {
        Product::factory()->inCategory($i > 4 ? $other : $shoes)->create([
            'id' => 9000 + $i,
            'name' => 'Товар '.$i,
            'sku' => 'SNAP-'.$i,
            'brand' => 'Марка',
            'short_description' => 'Описание',
            'description' => '<p>Текст</p>',
            'base_price' => (100 * $i).'.00',
            'compare_at_price' => $i === 2 ? '900.00' : null,
            'stock_qty' => $i === 3 ? 0 : 5,
            'is_featured' => $i <= 3,
            'is_new' => $i >= 4,
            'created_at' => Carbon::parse('2026-01-01')->addDays($i),
        ]);
    }
}

/** @return list<array<string, mixed>> */
function snapshotBlocks(string $first): array
{
    $slide = [
        'title' => 'Распродажа', 'subtitle' => 'До конца недели', 'image_alt' => 'Витрина', 'button_text' => 'Смотреть', 'button_link' => '/catalog',
        'image' => bannerImage('a'), 'image_mobile' => ['large' => 'home/m-1600.webp', 'small' => 'home/m-800.webp', 'width' => 800, 'height' => 900],
    ];
    $lead = $first === 'slider'
        ? homeBlock('slider', ['autoplay' => true, 'interval' => 4, 'slides' => [$slide, ['title' => 'Второй', 'image' => bannerImage('b')]]])
        : homeBlock('banner', $slide);

    return [
        $lead,
        homeBlock('categories', ['title' => 'Разделы', 'mode' => 'auto', 'max_count' => 8]),
        homeBlock('categories', ['mode' => 'selected', 'categories' => [903], 'max_count' => 3]),
        homeBlock('products', ['title' => 'Хиты', 'source' => 'hits', 'limit' => 8, 'sort' => 'default', 'show_all' => true]),
        homeBlock('products', ['title' => 'Новинки', 'source' => 'new', 'limit' => 4, 'sort' => 'price_asc', 'show_all' => true]),
        homeBlock('products', ['title' => 'Скидки', 'source' => 'discounted', 'limit' => 4, 'sort' => 'price_desc', 'show_all' => true]),
        homeBlock('products', ['source' => 'category', 'category_id' => 901, 'limit' => 4, 'sort' => 'new', 'show_all' => true]),
        homeBlock('products', ['title' => 'Выбор', 'source' => 'manual', 'product_ids' => [9005, 9001], 'limit' => 4, 'sort' => 'default', 'show_all' => false]),
        homeBlock('text', ['title' => 'О нас', 'content' => '<p>Мы <strong>работаем</strong></p>']),
        homeBlock('advantages', ['items' => [['icon' => 'star', 'title' => 'Качество', 'text' => 'Проверено']]]),
        homeBlock('html', ['html' => '<div class="raw">raw</div>']),
        homeBlock('text', ['title' => 'Скрытый', 'content' => '<p>нет</p>', 'visible' => false]),
    ];
}

/** Home page `<main>`, preload links and the cold-cache query count. */
function snapshotHome(): string
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->get(route('home'))->assertOk();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    preg_match_all('~<link rel="preload" as="image"[^>]*>~', $response->getContent(), $preload);
    $body = implode("\n", $preload[0])."\n<main>".homeMain($response)."</main>\n";
    $body = preg_replace('~name="_token" value="[^"]*"~', 'name="_token" value="CSRF"', $body);

    // The category sections get random heading ids on every render.
    $body = preg_replace('~home-(cat|bento)-[A-Za-z0-9]{6}~', 'home-$1-ID', $body);

    return $body.'queries: '.$queries."\n";
}

it('renders the home page exactly as before stage 28 (PB-01)', function (string $theme, string $case): void {
    snapshotCatalog();
    $appearance = app(AppearanceSettings::class);
    $appearance->theme_id = $theme;
    $appearance->save();
    storeHomeBlocks($case === 'fallback' ? [] : snapshotBlocks($case));
    Cache::flush();

    $html = snapshotHome();
    $file = __DIR__.'/../../Fixtures/home-snapshot/'.$theme.'-'.$case.'.html';

    if (getenv('UPDATE_SNAPSHOTS') === '1') {
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $html);
    }

    expect($html)->toBe(file_get_contents($file));
})->with(['korall', 'grafit', 'volt', 'pudra'])->with(['banner', 'slider', 'fallback']);
