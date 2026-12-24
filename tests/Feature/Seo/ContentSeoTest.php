<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/blog.php';

use App\Jobs\GenerateSitemap;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\IndexNowUrl;
use App\Models\Product;
use App\Services\Collections\CollectionSaver;
use App\Services\Seo\SitemapGenerator;
use App\Settings\CatalogSettings;
use App\Settings\ContentSettings;
use App\Settings\MarketingSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Cache::flush();
    config(['app.url' => 'https://shop.test', 'shop.sitemap_rebuild_on_change' => true]);
});

/** @return list<string> paths of the generated sitemap */
function contentSitemap(): array
{
    $directory = SitemapGenerator::directory();
    File::ensureDirectoryExists($directory);
    app(SitemapGenerator::class)->generate($directory);
    preg_match_all('~<loc>https://shop\.test([^<]*)</loc>~', (string) file_get_contents($directory.'/sitemap.xml'), $matches);

    return array_map(html_entity_decode(...), $matches[1]);
}

function seoIndexNow(): void
{
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => '0123456789abcdef0123456789abcdef']);
}

/** @return list<string> the queued paths, which are then removed */
function takeQueued(): array
{
    $paths = IndexNowUrl::query()->where('is_queued', true)->orderBy('path')->pluck('path')->all();
    IndexNowUrl::query()->delete();

    return $paths;
}

/** A category whose filter page «Цвет: Красный» is indexable. */
function attrCollectionFixture(): array
{
    attrMigrated();
    $category = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
    $color = facetAttr('color', attributes: ['index_single_value' => true]);
    $red = facetValue($color, 'red', 'Красный');
    facetSet($category, [$color]);
    $product = groupProduct($category, 'Туфли');
    DB::table('product_attribute_values')->insert(['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $red->id]);
    setSettings(CatalogSettings::class, ['seo_single_value_min_products' => 1]);

    return ['category' => $category, 'attribute' => $color, 'value' => $red];
}

it('lists visible articles, rubrics and indexable collections in the sitemap (BL-18, CL-21)', function (): void {
    Product::factory()->create(['brand' => 'A']);
    $rubric = BlogRubric::factory()->create(['slug' => 'sovety']);
    BlogRubric::factory()->create(['slug' => 'pustaya']);
    article(['slug' => 'vidna', 'rubric_id' => $rubric->id]);
    article(['slug' => 'skrytaya', 'noindex' => true]);
    article(['slug' => 'potom', 'published_at' => now()->addDay()]);
    colRules(['brands' => ['A']], ['slug' => 'brand-a']);
    colRules(['brands' => ['A']], ['slug' => 'noindex', 'noindex' => true]);
    colRules(['brands' => ['Z']], ['slug' => 'pusto']);

    $off = contentSitemap();
    expect(preg_grep('~/blog|/collections~', $off))->toBe([]);

    enableBlog();
    colEnable();
    $on = contentSitemap();

    expect(array_values(preg_grep('~/blog|/collections~', $on)))->toEqualCanonicalizing([
        '/blog', '/blog/rubric/sovety', '/blog/vidna', '/collections', '/collections/brand-a',
    ])->and(array_values(array_diff($on, $off)))->toHaveCount(5);
});

it('leaves a filter page to the collection that owns it (CL-20, CL-21)', function (): void {
    $category = attrCollectionFixture();
    colEnable();
    colRules(['categories' => [$category['category']->id], 'attributes' => [['attribute_id' => $category['attribute']->id, 'value_ids' => [$category['value']->id]]]], ['slug' => 'krasnye']);

    $paths = contentSitemap();

    expect($paths)->toContain('/collections/krasnye')
        ->and(preg_grep('~/catalog/obuv\?~', $paths))->toBe([]);
});

it('requests a sitemap rebuild on publication, deletion and a collection change, not while off (BL-18, CL-21)', function (): void {
    Queue::fake();
    article(['slug' => 'a']);
    Queue::assertNotPushed(GenerateSitemap::class);

    enableBlog();
    Queue::fake();
    $post = article(['slug' => 'b']);
    Queue::assertPushed(GenerateSitemap::class);
    Queue::fake();
    $post->delete();
    Queue::assertPushed(GenerateSitemap::class);

    colEnable();
    Queue::fake();
    $collection = colRules(['new_days' => 1]);
    Queue::assertPushed(GenerateSitemap::class);
    Queue::fake();
    $collection->update(['noindex' => true]);
    Queue::assertPushed(GenerateSitemap::class);
});

it('queues an article and the lists on publication and removal, both addresses on a new slug (BL-19)', function (): void {
    seoIndexNow();
    $rubric = BlogRubric::factory()->create(['slug' => 'sovety']);
    article(['slug' => 'off']);
    takeQueued();

    enableBlog();
    takeQueued();
    $post = article(['slug' => 'kak', 'rubric_id' => $rubric->id]);
    expect(takeQueued())->toBe(['/blog', '/blog/kak', '/blog/rubric/sovety']);

    $post->update(['excerpt' => 'Новый анонс']);
    expect(takeQueued())->toBe(['/blog/kak']);

    $post->update(['slug' => 'inache']);
    expect(takeQueued())->toBe(['/blog/inache', '/blog/kak']);

    $post->update(['related_ids' => [1]]);
    expect(takeQueued())->toBe([]);

    $post->delete();
    expect(takeQueued())->toBe(['/blog', '/blog/inache', '/blog/rubric/sovety']);

    BlogPost::factory()->create(['slug' => 'chernovik'])->update(['title' => 'Другой']);
    expect(takeQueued())->toBe([]);
});

it('queues a rubric with visible articles on a change and on deletion (BL-19)', function (): void {
    seoIndexNow();
    enableBlog();
    $empty = BlogRubric::factory()->create(['slug' => 'pustaya']);
    $rubric = BlogRubric::factory()->create(['slug' => 'sovety']);
    article(['rubric_id' => $rubric->id]);
    takeQueued();

    $empty->update(['name' => 'Всё ещё пустая']);
    expect(takeQueued())->toBe([]);

    $rubric->update(['slug' => 'pomosch']);
    expect(takeQueued())->toBe(['/blog/rubric/pomosch', '/blog/rubric/sovety']);

    $rubric->delete();
    expect(takeQueued())->toBe(['/blog/rubric/pomosch']);
});

it('queues a collection on its changes, both addresses on a new slug, never a draft (CL-21)', function (): void {
    [$a, $b, $c] = Product::factory()->count(3)->create()->all();
    seoIndexNow();
    colManual([$a->id], ['slug' => 'off']);
    takeQueued();

    colEnable();
    $collection = colManual([$a->id], ['slug' => 'vybor']);
    expect(takeQueued())->toBe(['/collections/vybor']);

    app(CollectionSaver::class)->save($collection, ['product_ids' => [$b->id, $a->id]]);
    expect(takeQueued())->toBe(['/collections/vybor']);

    app(CollectionSaver::class)->addProducts($collection, [$c->id]);
    expect(takeQueued())->toBe(['/collections/vybor']);

    $collection->update(['slug' => 'luchshee']);
    expect(takeQueued())->toBe(['/collections/luchshee', '/collections/vybor']);

    $collection->update(['is_active' => false]);
    expect(takeQueued())->toBe(['/collections/luchshee']);

    $collection->update(['name' => 'Черновик']);
    $collection->delete();
    expect(takeQueued())->toBe([]);
});

it('adds the «Статьи» and «Подборки» sections to llms.txt and keeps it unchanged while off (BL-21, CL-22)', function (): void {
    Product::factory()->create(['brand' => 'A']);
    article(['slug' => 'kak', 'title' => 'Как выбрать']);
    article(['slug' => 'skrytaya', 'title' => 'Скрытая', 'noindex' => true]);
    colRules(['brands' => ['A']], ['slug' => 'brand-a', 'name' => 'Бренд А']);
    $before = (string) $this->get('/llms.txt')->getContent();

    enableBlog();
    colEnable();
    $on = (string) $this->get('/llms.txt')->getContent();

    expect($before)->not->toContain('## Статьи')->not->toContain('## Подборки')
        ->and($on)->toContain('## Статьи')->toContain('[Блог](https://shop.test/blog)')->toContain('[Как выбрать](https://shop.test/blog/kak)')
        ->toContain('## Подборки')->toContain('[Бренд А](https://shop.test/collections/brand-a)')
        ->not->toContain('Скрытая');

    enableBlog(['blog_in_llms' => false]);
    colEnable(['collections_in_llms' => false]);
    expect((string) $this->get('/llms.txt')->getContent())->toBe($before);
});

it('does not offer a new article or collection marked «Не индексировать» to IndexNow (FD-17)', function (): void {
    seoIndexNow();
    enableBlog();
    colEnable();
    $product = Product::factory()->create();
    takeQueued();

    article(['slug' => 'skrytaya', 'noindex' => true]);
    expect(takeQueued())->toBe(['/blog']);

    BlogPost::factory()->create(['slug' => 'chernovik', 'noindex' => true])
        ->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();
    expect(takeQueued())->toBe(['/blog']);

    colManual([$product->id], ['slug' => 'tikho', 'noindex' => true]);
    expect(takeQueued())->toBe([]);
});

it('still announces the deletion of a visible collection marked «Не индексировать» (CL-21)', function (): void {
    seoIndexNow();
    colEnable();
    $product = Product::factory()->create();
    $collection = colManual([$product->id], ['slug' => 'bylo']);
    takeQueued();

    $collection->update(['noindex' => true]);
    takeQueued();

    $collection->delete();
    expect(takeQueued())->toBe(['/collections/bylo']);
});

it('asks for a sitemap on saved settings only when a switch or the list page changed (BL-18, CL-21)', function (): void {
    Queue::fake();
    enableBlog(['blog_enabled' => false, 'blog_title' => 'Журнал']);
    colEnable(['collections_enabled' => false, 'collections_title' => 'Наборы']);
    Queue::assertNotPushed(GenerateSitemap::class);

    foreach ([['blog_enabled' => true], ['collections_enabled' => true], ['collections_index_enabled' => false]] as $values) {
        Queue::fake();
        setSettings(ContentSettings::class, $values);
        Queue::assertPushed(GenerateSitemap::class);
    }

    Queue::fake();
    setSettings(ContentSettings::class, ['blog_title' => 'Новости']);
    Queue::assertNotPushed(GenerateSitemap::class);
});
