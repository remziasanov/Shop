<?php

declare(strict_types=1);

use App\Enums\BlockPlace;
use App\Enums\CategoryAccessMode;
use App\Enums\StorefrontSection;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Blocks\BlockRenderer;
use App\Services\Blog\BlogPosts;
use App\Services\Blog\BlogPublisher;
use App\Services\Catalog\CatalogVersion;
use App\Services\Themes\ThemePreview;
use App\Support\Money;
use App\Support\TelegramMode;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-24 12:00:00');
    enableBlog();
});

/** SQL of one request that touches a blog table. */
function blogQueries(string $url, int &$total = 0): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get($url)->assertOk();
    $log = collect(DB::getQueryLog());
    DB::disableQueryLog();
    $total = $log->count();

    return $log->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'blog_'))->values()->all();
}

it('lists articles newest first with rubric links, the intro and the date (BL-06, BL-08)', function (): void {
    enableBlog(['blog_title' => 'Журнал', 'blog_intro' => 'О вещах']);
    $rubric = BlogRubric::factory()->create(['name' => 'Обзоры', 'slug' => 'obzory']);
    BlogRubric::factory()->create(['name' => 'Пустая']);
    article(['title' => 'Старая', 'published_at' => now()->subWeek()]);
    article(['title' => 'Новая', 'rubric_id' => $rubric->id, 'excerpt' => null, 'content' => '<p>Начало <b>текста</b></p>']);

    $this->get('/blog')->assertOk()
        ->assertSeeInOrder(['Журнал', 'О вещах', 'Новая', 'Начало текста', 'Старая'])
        ->assertSee('href="/blog/rubric/obzory"', false)
        ->assertSee('23 декабря 2026')
        ->assertDontSee('Пустая');
});

it('pages the list and answers 404 past the last page (BL-09)', function (): void {
    enableBlog(['blog_per_page' => 6]);

    foreach (range(1, 7) as $i) {
        article(['title' => 'Запись номер '.$i, 'published_at' => now()->subDays(8 - $i)]);
    }

    $this->get('/blog')->assertSee('Запись номер 7')->assertDontSee('Запись номер 1<', false)->assertSee('?page=2', false);
    $this->get('/blog?page=2')->assertOk()->assertSee('Запись номер 1');
    $this->get('/blog?page=3')->assertNotFound();
    $this->get('/blog?page[]=x&utm=1')->assertOk();
});

it('has a page per active rubric with visible articles only (BL-05, BL-09)', function (): void {
    $shown = BlogRubric::factory()->create(['name' => 'Обзоры', 'slug' => 'obzory', 'description' => 'Про всё']);
    BlogRubric::factory()->inactive()->create(['slug' => 'off']);
    BlogRubric::factory()->create(['slug' => 'pusto']);
    article(['title' => 'В рубрике', 'rubric_id' => $shown->id]);
    article(['title' => 'Без рубрики']);
    article(['title' => 'Из выключенной', 'rubric_id' => BlogRubric::query()->where('slug', 'off')->value('id')]);

    $this->get('/blog/rubric/obzory')->assertOk()->assertSee('Про всё')->assertSee('В рубрике')->assertDontSee('Без рубрики');
    $this->get('/blog/rubric/off')->assertNotFound();
    $this->get('/blog/rubric/pusto')->assertNotFound();
    $this->get('/blog/rubric/net-takoi')->assertNotFound();
    $this->get('/blog')->assertSee('Из выключенной');

    $shown->delete();
    expect(BlogPost::query()->whereNotNull('rubric_id')->count())->toBe(1);
});

it('shows the author of the article or the default, never the staff account (BL-06)', function (): void {
    $staff = User::factory()->admin()->create(['name' => 'Секретный Сотрудник']);
    $post = article(['slug' => 'a', 'author_name' => null]);
    $post->forceFill(['created_by_user_id' => $staff->id])->save();

    $this->get('/blog/a')->assertDontSee('Секретный');

    enableBlog(['blog_show_author' => true, 'blog_default_author' => 'Редакция', 'blog_show_date' => false]);
    $this->get('/blog/a')->assertSee('Редакция')->assertDontSee('23 декабря 2026')->assertDontSee('Секретный');

    $post->update(['author_name' => 'Анна']);
    $this->get('/blog/a')->assertSee('Анна')->assertDontSee('Редакция');
});

it('shows products from blocks with the price of the viewer group and updates them on a price change (BL-07, NF-99)', function (): void {
    $category = Category::factory()->create();
    $product = Product::factory()->inCategory($category)->create(['name' => 'Ботинки зимние', 'base_price' => '1000.00', 'stock_qty' => 5]);
    $hidden = Product::factory()->inCategory($category)->create(['name' => 'Выключенный товар', 'is_active' => false]);
    article([
        'slug' => 'obzor',
        'content' => '<p>[product 1] остаётся текстом</p>',
        'blocks' => [homeBlock('products', ['source' => 'manual', 'product_ids' => [$product->id, $hidden->id], 'title' => 'Товары статьи'])],
    ]);

    $this->get('/blog/obzor')->assertOk()
        ->assertSee('[product 1] остаётся текстом')
        ->assertSee('Ботинки зимние')->assertSee(Money::format(100000))->assertDontSee('Выключенный товар')
        ->assertSee('action="/cart/add"', false);

    $product->update(['base_price' => '1500.00']);
    CatalogVersion::reset();
    $this->get('/blog/obzor')->assertSee(Money::format(150000));
});

it('builds and caches the cards of an article per group (BL-07, PB-05)', function (): void {
    $product = Product::factory()->create(['name' => 'Товар группы', 'base_price' => '1000.00', 'stock_qty' => 5]);
    $post = article(['blocks' => [homeBlock('products', ['source' => 'manual', 'product_ids' => [$product->id]])]]);
    $html = fn (): string => app(BlockRenderer::class)->place(BlockPlace::Article, $post->id, $post->blocks)['html'];

    $retail = $html();
    app(ViewerContext::class)->actingAs(CustomerGroup::factory()->discount(10)->create());
    $wholesale = $html();

    expect($retail)->toContain(Money::format(100000))->and($wholesale)->toContain(Money::format(90000))
        ->and(array_filter(array_keys(invade(Cache::store()->getStore())->storage), fn (string $key): bool => str_starts_with($key, 'blocks:article:')))->toHaveCount(2);
});

it('leaves out products of a hidden category and the whole block without the «Каталог» section (BL-07, PB-09)', function (): void {
    $open = Category::factory()->create();
    $closed = Category::factory()->create();
    $shown = groupProduct($open, 'Открытый товар');
    $hidden = groupProduct($closed, 'Закрытый товар', ['base_price' => '555.00']);
    article(['slug' => 'a', 'blocks' => [homeBlock('products', ['source' => 'manual', 'product_ids' => [$shown->id, $hidden->id], 'title' => 'Блок товаров'])]]);

    configureGuest([], CategoryAccessMode::AllExcept, [$closed]);
    $this->get('/blog/a')->assertOk()->assertSee('Открытый товар')->assertDontSee('Закрытый товар')->assertDontSee(Money::format(55500));

    $sections = array_values(array_filter(StorefrontSection::cases(), fn (StorefrontSection $section): bool => $section !== StorefrontSection::Catalog));
    configureGuest(['visible_sections' => array_map(fn (StorefrontSection $section): string => $section->value, $sections)], CategoryAccessMode::All);
    $this->get('/blog/a')->assertOk()->assertDontSee('Блок товаров')->assertDontSee('Открытый товар');
});

it('sanitizes the article text and escapes plain fields (BL-02, NF-101)', function (): void {
    $post = article([
        'slug' => 'xss',
        'title' => '<script>alert("t")</script>',
        'excerpt' => '"><img src=x onerror=alert(1)>',
        'author_name' => '<b onmouseover=alert(2)>x</b>',
        'content' => '<p onclick="alert(3)">ok</p><script>alert(4)</script><a href="javascript:alert(5)">l</a>',
    ]);
    enableBlog(['blog_show_author' => true]);

    expect($post->content)->not->toContain('script')->not->toContain('onclick')->not->toContain('javascript:');

    foreach (['/blog/xss', '/blog', '/blog/rss.xml'] as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        expect($html)->not->toContain('<script>alert')->not->toContain('<img src=x')->not->toContain('<b onmouseover')->not->toContain('javascript:alert');
    }
});

it('orders «Читайте также»: picked, same rubric, newest; never itself or a hidden one (BL-11)', function (): void {
    $rubric = BlogRubric::factory()->create();
    $picked = article(['title' => 'Выбранная вручную', 'published_at' => now()->subMonth()]);
    $draft = BlogPost::factory()->create(['title' => 'Скрытый черновик']);
    $same = article(['title' => 'Из той же рубрики', 'rubric_id' => $rubric->id, 'published_at' => now()->subWeeks(2)]);
    article(['title' => 'Свежая посторонняя']);
    article(['title' => 'Старая посторонняя', 'published_at' => now()->subYear()]);
    $post = article(['title' => 'Текущая статья', 'slug' => 'tekushchaya', 'rubric_id' => $rubric->id, 'related_ids' => [$draft->id, $picked->id]]);

    $titles = array_column(array_map(fn ($card): array => (array) $card, app(BlogPosts::class)->related($post, 3)), 'title');
    expect($titles)->toBe(['Выбранная вручную', 'Из той же рубрики', 'Свежая посторонняя']);

    $this->get('/blog/tekushchaya')->assertSee('Читайте также')->assertSeeInOrder($titles);

    Cache::flush();
    enableBlog(['blog_related_count' => 0]);
    $this->get('/blog/tekushchaya')->assertDontSee('Читайте также');
});

it('keeps the list and the article within the query budget and reads no blog table when warm (BL-12, NF-100)', function (): void {
    $rubric = BlogRubric::factory()->create(['slug' => 'r']);

    foreach (range(1, 14) as $i) {
        article(['rubric_id' => $rubric->id]);
    }

    article(['slug' => 'glavnaya', 'rubric_id' => $rubric->id]);

    foreach (['/blog', '/blog/rubric/r'] as $url) {
        $total = 0;
        expect(count(blogQueries($url, $total)))->toBeLessThanOrEqual(4)->and($total)->toBeLessThanOrEqual(30);
        expect(blogQueries($url, $total))->toBe([]);
    }

    $total = 0;
    // The article with its rubric and at most two for «Читайте также».
    expect(count(blogQueries('/blog/glavnaya', $total)))->toBeLessThanOrEqual(3)->and($total)->toBeLessThanOrEqual(30);
    expect(count(blogQueries('/blog/glavnaya', $total)))->toBe(1)->and($total)->toBeLessThanOrEqual(30);
});

it('moves the catalog version once per operation and not for drafts (BL-12)', function (): void {
    $version = function (): string {
        CatalogVersion::reset();

        return CatalogVersion::current();
    };
    $drafts = BlogPost::factory()->count(3)->create();
    $before = $version();

    $drafts->first()->update(['title' => 'Правка черновика']);
    expect($version())->toBe($before);

    $written = 0;
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        $written += $event->key === CatalogVersion::KEY ? 1 : 0;
    });
    app(BlogPublisher::class)->publishMany($drafts, User::factory()->admin()->create());

    expect($written)->toBe(1)->and($version())->not->toBe($before);
});

it('does not cache anything in the staff theme preview (TH-30, BL-12)', function (): void {
    article(['slug' => 'a']);

    $this->actingAs(staffWith(['dashboard.view', 'settings.appearance.update']))
        ->withSession([ThemePreview::SESSION_KEY => ['theme_id' => 'monohrom', 'overrides' => []]]);
    $this->get('/blog')->assertOk();
    $this->get('/blog/a')->assertOk();

    expect(array_filter(array_keys(invade(Cache::store()->getStore())->storage), fn (string $key): bool => str_starts_with($key, 'blog:')))->toBe([]);
});

it('adds the «Статьи» block of the home page from the latest visible articles (BL-14)', function (): void {
    $rubric = BlogRubric::factory()->create(['slug' => 'r']);
    article(['title' => 'Свежая на главной', 'rubric_id' => $rubric->id]);
    article(['title' => 'Запланированная', 'published_at' => now()->addDay()]);
    storeHomeBlocks([homeBlock('posts', ['title' => 'Из блога', 'rubric_id' => $rubric->id, 'count' => 3, 'show_all' => true])]);

    $this->get('/')->assertOk()->assertSee('Свежая на главной')->assertDontSee('Запланированная')->assertSee('href="/blog/rubric/r"', false);
    expect(app(BlogPosts::class)->indexUrl(null))->toBe('/blog')
        ->and(app(BlogPosts::class)->rubricOptions())->toBe([$rubric->id => $rubric->name]);
});

it('works in the Mini App with the Telegram layout and keeps the pages out of search (BL-15)', function (): void {
    article(['slug' => 'a', 'title' => 'В Телеграме']);

    $this->withSession([TelegramMode::SESSION_KEY => true]);

    foreach (['/blog', '/blog/a'] as $url) {
        $this->get($url)->assertOk()->assertSee('data-tg-topbar', false)->assertSee('В Телеграме')->assertSee('noindex,nofollow', false);
    }
});
