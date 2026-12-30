<?php

declare(strict_types=1);

use App\Enums\AttributeType;
use App\Enums\BlockPlace;
use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\IndexNowUrl;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Blocks\BlockSaver;
use App\Services\Blocks\BlockSchema;
use App\Services\Blocks\FaqItems;
use App\Services\Blog\BlogPostCard;
use App\Services\Blog\Contracts\BlogPosts;
use App\Services\Collections\CollectionTile;
use App\Services\Collections\Contracts\CollectionScope;
use App\Services\Home\HomeImages;
use App\Services\Seo\SeoBuilder;
use App\Services\Themes\ThemePreview;
use App\Settings\ContentSettings;
use App\Settings\MarketingSettings;
use App\Support\TelegramMode;
use Filament\Forms\Components\Builder\Block;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

require_once __DIR__.'/../../Support/home.php';

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
});

function contentSettings(array $values): void
{
    $settings = app(ContentSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
}

/** @return list<array<string, mixed>> */
function faqBlocks(string $question = 'Как доставить?', array $data = []): array
{
    return [homeBlock('faq', $data + ['title' => 'Вопросы', 'items' => [['question' => $question, 'answer' => '<p>Курьером, <a href="/page/x">подробнее</a></p>']]])];
}

/** @return list<array<string, mixed>> the ld+json objects of one type */
function jsonLdOf(string $html, string $type): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $matches);

    return array_values(array_filter(
        array_map(fn (string $json): array => json_decode($json, true), $matches[1]),
        fn (array $data): bool => ($data['@type'] ?? null) === $type,
    ));
}

/** Fake sources, as tasks 2 and 3 will provide them. */
function fakeContentSources(): void
{
    app()->instance(BlogPosts::class, new class implements BlogPosts
    {
        public function latest(?int $rubricId, int $limit): array
        {
            return [new BlogPostCard('Статья о кроссовках', '/blog/a', 'Коротко')];
        }

        public function indexUrl(?int $rubricId): ?string
        {
            return '/blog';
        }

        public function rubricOptions(): array
        {
            return [];
        }
    });
    app()->instance(CollectionScope::class, new class implements CollectionScope
    {
        public function apply(Builder $query, int $collectionId): bool
        {
            $query->where('sku', 'IN-COLLECTION');

            return $collectionId === 1;
        }

        public function orderByDefault(Builder $query, int $collectionId): void
        {
            $query->orderBy('id');
        }

        public function url(int $collectionId): ?string
        {
            return '/collections/gifts';
        }

        public function tiles(?array $ids, int $limit): array
        {
            return [new CollectionTile('Подарки', '/collections/gifts', 2)];
        }

        public function indexUrl(): ?string
        {
            return '/collections';
        }

        public function options(): array
        {
            return [1 => 'Подарки'];
        }
    });
}

it('renders the blocks of a page after its text, sanitized and without hidden ones (PB-02)', function (): void {
    $page = Page::factory()->create(['content' => '<p>Текст страницы</p>', 'blocks' => [
        homeBlock('text', ['title' => 'Блок', 'content' => '<p>из блока</p><script>evil()</script>']),
        homeBlock('text', ['title' => 'Скрытый', 'content' => '<p>x</p>', 'visible' => false]),
        ['type' => 'unknown', 'data' => []],
    ]]);

    $this->get($page->url())->assertOk()
        ->assertSeeInOrder(['Текст страницы', 'из блока'])
        ->assertDontSee('evil()', false)
        ->assertDontSee('Скрытый');
});

it('hides the blocks with the page from a group that may not see it (PB-04)', function (): void {
    $page = Page::factory()->create(['visible_group_ids' => [], 'blocks' => faqBlocks()]);

    $this->get($page->url())->assertNotFound();
});

it('shows category blocks only on the first page without filters; a sort order does not count (PB-04)', function (): void {
    $category = Category::factory()->create([
        'blocks_top' => [homeBlock('text', ['content' => '<p>над товарами</p>'])],
        'blocks_bottom' => [homeBlock('text', ['content' => '<p>под товарами</p>'])],
    ]);
    Product::factory()->count(30)->inCategory($category)->create(['brand' => 'Марка']);
    $url = route('catalog.category', $category->slug);

    $this->get($url)->assertOk()->assertSeeInOrder(['над товарами', 'data-listing', 'под товарами'], false);
    $this->get($url.'?sort=new')->assertSee('над товарами')->assertSee('под товарами');

    foreach (['?page=2', '?brands[0]=Марка', '?in_stock=1'] as $query) {
        $this->get($url.$query)->assertOk()->assertDontSee('над товарами')->assertDontSee('под товарами');
    }
});

it('never renders a type that the place does not allow, even from the database (PB-02)', function (): void {
    $category = Category::factory()->create([
        'blocks_top' => [homeBlock('html', ['html' => '<b>raw-top</b>']), homeBlock('faq', faqBlocks()[0]['data'])],
        'blocks_bottom' => [homeBlock('banner', ['title' => 'Баннер снизу', 'image' => bannerImage()])],
    ]);

    $this->get(route('catalog.category', $category->slug))->assertOk()
        ->assertDontSee('raw-top', false)->assertDontSee('Как доставить?')->assertDontSee('Баннер снизу');
});

it('drops unknown types and fields, unsafe links and empty questions on save (PB-07, PB-11)', function (): void {
    $clean = app(BlockSchema::class)->clean(BlockPlace::Article, [
        homeBlock('slider'),
        homeBlock('posts'),
        homeBlock('products', ['limit' => 500, 'category_id' => '7', 'evil' => 'x', 'source' => 'nonsense']),
        homeBlock('banner', ['button_link' => 'javascript:alert(1)']),
        homeBlock('faq', ['items' => [['question' => '', 'answer' => '<p>a</p>'], ['question' => 'b', 'answer' => '<p> </p>'], ['question' => 'c', 'answer' => '<p>ок</p><script>x</script>']]]),
    ]);

    expect(array_column($clean, 'type'))->toBe(['products', 'banner', 'faq'])
        ->and($clean[0]['data'])->toBe(['limit' => 24, 'category_id' => 7, 'source' => 'hits', 'visible' => true])
        ->and($clean[1]['data']['button_link'])->toBeNull()
        ->and($clean[2]['data']['items'])->toBe([['question' => 'c', 'answer' => '<p>ок</p>']]);
});

it('limits the number and the size of the blocks of a place (PB-02)', function (): void {
    $saver = app(BlockSaver::class);
    $admin = User::factory()->admin()->create();
    $text = fn (int $size): array => homeBlock('text', ['content' => '<p>'.str_repeat('a', $size).'</p>']);

    expect(fn () => $saver->prepare(BlockPlace::Page, $admin, array_fill(0, 31, $text(1)), null, 'data.blocks'))->toThrow(ValidationException::class)
        ->and(fn () => $saver->prepare(BlockPlace::Page, $admin, [$text(210_000)], null, 'data.blocks'))->toThrow(ValidationException::class)
        ->and($saver->prepare(BlockPlace::Page, $admin, [$text(1)], null, 'data.blocks'))->toHaveCount(1)
        ->and($saver->prepare(BlockPlace::Page, $admin, [], null, 'data.blocks'))->toBeNull();
});

// ------------------------------------------------------------------ FAQ (PB-11…PB-14)

it('outputs questions as details and one FAQPage with plain unique questions (PB-12, PB-14)', function (): void {
    $page = Page::factory()->create(['blocks' => [
        ...faqBlocks('Как доставить?', ['open_first' => true]),
        ...faqBlocks('Как доставить?'),
        ...faqBlocks('Можно вернуть?'),
        ...faqBlocks('Без разметки', ['json_ld' => false]),
    ]]);

    $html = $this->get($page->url())->assertOk()->assertSee('<details class="group px-4"  open >', false)->assertSee('Без разметки')->getContent();
    $faq = jsonLdOf($html, 'FAQPage');

    expect($faq)->toHaveCount(1)
        ->and(array_column($faq[0]['mainEntity'], 'name'))->toBe(['Как доставить?', 'Можно вернуть?'])
        ->and($faq[0]['mainEntity'][0]['acceptedAnswer']['text'])->toBe('Курьером, подробнее');
});

it('leaves the markup out when switched off and keeps the block (PB-14)', function (): void {
    contentSettings(['faq_json_ld' => false]);
    $page = Page::factory()->create(['blocks' => faqBlocks()]);

    $html = $this->get($page->url())->assertSee('Как доставить?')->getContent();

    expect(jsonLdOf($html, 'FAQPage'))->toBe([]);
});

it('adds the FAQPage on the home page and below a category, not on page 2 (PB-13, PB-14)', function (): void {
    storeHomeBlocks(faqBlocks());
    $category = Category::factory()->create(['blocks_bottom' => faqBlocks()]);
    Product::factory()->count(30)->inCategory($category)->create();
    $url = route('catalog.category', $category->slug);

    expect(jsonLdOf($this->get(route('home'))->getContent(), 'FAQPage'))->toHaveCount(1)
        ->and(jsonLdOf($this->get($url)->getContent(), 'FAQPage'))->toHaveCount(1)
        ->and(jsonLdOf($this->get($url.'?page=2')->getContent(), 'FAQPage'))->toBe([]);
});

it('collects at most 50 questions (PB-14)', function (): void {
    $items = array_map(fn (int $i): array => ['question' => 'Q'.$i, 'answer' => 'A'], range(1, 60));

    expect(FaqItems::collect($items))->toHaveCount(50);
});

// ------------------------------------------------------------------ cache (PB-05)

it('caches the blocks without queries, with a CSRF token of the session, until the version moves (PB-05)', function (): void {
    $product = Product::factory()->featured()->create(['name' => 'Товар из блока']);
    $page = Page::factory()->create(['blocks' => [homeBlock('products', ['source' => 'hits'])]]);
    $this->get($page->url())->assertSee('Товар из блока');

    $key = collect(invade(Cache::store()->getStore())->storage)->keys()->first(fn (string $k): bool => str_starts_with($k, 'blocks:page:'));
    expect($key)->not->toBeNull()
        ->and(Cache::get($key)['html'])->toContain('__HOME_CSRF_TOKEN__');

    DB::enableQueryLog();
    $this->get($page->url())->assertDontSee('__HOME_CSRF_TOKEN__');
    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'from "products"') || str_contains($q['query'], 'from `products`')))->toHaveCount(0);

    $product->update(['name' => 'Переименованный']);
    $this->get($page->url())->assertSee('Переименованный');
});

it('keeps product blocks away from a group without the catalog (PB-09)', function (): void {
    Product::factory()->featured()->create(['name' => 'Закрытый товар']);
    configureGuest(['visible_sections' => []]);
    $page = Page::factory()->create(['blocks' => [homeBlock('products', ['source' => 'hits'])]]);
    app()->forgetInstance(ViewerContext::class);

    $this->get($page->url())->assertOk()->assertDontSee('Закрытый товар');
});

// ------------------------------------------------------------------ posts and collections (PB-03, BL-14)

it('renders nothing and asks no source while the blog and collections are off (PB-03)', function (): void {
    // Sources that have something to show: only the switches keep the blocks away.
    fakeContentSources();
    Product::factory()->create(['sku' => 'IN-COLLECTION', 'name' => 'Из подборки']);
    $page = Page::factory()->create(['blocks' => [
        homeBlock('posts', ['title' => 'Свежие статьи']),
        homeBlock('collections', ['title' => 'Наши подборки']),
        homeBlock('products', ['title' => 'Товары подборки', 'source' => 'collection', 'collection_id' => 1]),
    ]]);

    $this->get($page->url())->assertOk()
        ->assertDontSee('Свежие статьи')->assertDontSee('Наши подборки')->assertDontSee('Товары подборки')->assertDontSee('Из подборки');
});

it('renders articles, tiles and the products of a collection from the sources once enabled (PB-03)', function (): void {
    contentSettings(['blog_enabled' => true, 'collections_enabled' => true]);
    fakeContentSources();
    Product::factory()->create(['sku' => 'IN-COLLECTION', 'name' => 'Из подборки']);
    Product::factory()->create(['sku' => 'OTHER', 'name' => 'Посторонний']);
    $page = Page::factory()->create(['blocks' => [
        homeBlock('posts', ['title' => 'Свежие статьи']),
        homeBlock('collections', ['title' => 'Наши подборки']),
        homeBlock('products', ['title' => 'Товары подборки', 'source' => 'collection', 'collection_id' => 1]),
    ]]);

    $this->get($page->url())->assertOk()
        ->assertSee('Статья о кроссовках')->assertSee('2 товара')->assertSee('Из подборки')->assertDontSee('Посторонний')
        ->assertSee('href="/collections/gifts"', false)->assertSee('href="/blog"', false);
});

// ------------------------------------------------------------------ editors (PB-06)

it('saves page blocks from the form, processing and later deleting their images (PB-06)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreatePage::class)->fillForm([
        'title' => 'С блоками',
        'blocks' => [homeBlock('image', ['image_upload' => [UploadedFile::fake()->image('a.jpg', 2000, 1000)], 'image_alt' => 'Фото', 'link' => '/catalog'])],
    ])->call('create')->assertHasNoFormErrors();

    $page = Page::query()->where('title', 'С блоками')->sole();
    $image = $page->blocks[0]['data']['image'];
    Storage::disk('public')->assertExists([$image['large'], $image['small']]);
    expect($image['width'])->toBe(1600);
    $this->get($page->url())->assertSee('alt="Фото"', false);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->call('save')->assertHasNoFormErrors();
    expect($page->refresh()->blocks[0]['data']['image'])->toBe($image);

    $page->delete();
    Storage::disk('public')->assertMissing([$image['large'], $image['small']]);
});

it('neither shows nor changes an html block without html_block.edit (PB-06)', function (): void {
    $blocks = [homeBlock('html', ['html' => '<i>admin only</i>']), homeBlock('text', ['content' => '<p>t</p>'])];
    $page = Page::factory()->create(['blocks' => $blocks]);
    $category = Category::factory()->create(['blocks_bottom' => $blocks]);
    $this->actingAs(staffWith(['dashboard.view', 'pages.view', 'pages.update', 'categories.view', 'categories.update']));

    foreach ([[EditPage::class, $page, 'blocks'], [EditCategory::class, $category, 'blocks_bottom']] as [$screen, $record, $field]) {
        $test = Livewire::test($screen, ['record' => $record->getRouteKey()]);
        expect(json_encode($test->get('data.'.$field)))->not->toContain('admin only');

        $test->fillForm([$field => [homeBlock('html', ['html' => '<i>injected</i>']), homeBlock('text', ['content' => '<p>новый</p>'])]])
            ->call('save')->assertHasNoFormErrors();
        $saved = $record->refresh()->{$field};

        expect(json_encode($saved))->not->toContain('injected')
            ->and($saved[0]['data']['html'])->toBe('<i>admin only</i>')
            ->and($saved[1]['data']['content'])->toBe('<p>новый</p>');
    }
});

it('offers the articles and collections blocks only while on, and keeps a saved one editable (PB-03)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $types = function (Page $page): array {
        $builder = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance()->getSchema('form')->getComponent(
            fn (mixed $component): bool => $component instanceof Filament\Forms\Components\Builder,
            withHidden: true,
        );

        return array_map(fn (Block $block): string => $block->getName(), array_values($builder->getBlockPickerBlocks()));
    };

    expect($types(Page::factory()->create()))->toContain('faq', 'image')->not->toContain('posts', 'collections')
        ->and($types(Page::factory()->create(['blocks' => [homeBlock('posts')]])))->toContain('posts')->not->toContain('collections');

    contentSettings(['blog_enabled' => true, 'collections_enabled' => true]);
    expect($types(Page::factory()->create()))->toContain('posts', 'collections');
});

// ------------------------------------------------------------------ review of PR #84

it('keeps «<» and «>» of a question in the FAQPage (PB-14)', function (): void {
    $page = Page::factory()->create(['blocks' => faqBlocks("Цена  <1000\n и >500?")]);

    $faq = jsonLdOf($this->get($page->url())->getContent(), 'FAQPage');

    expect($faq[0]['mainEntity'][0]['name'])->toBe('Цена <1000 и >500?');
});

it('adds no FAQPage to a page that is not indexed (PB-14)', function (): void {
    // The guest does not see the page, so for the customer who does it is noindex.
    $group = CustomerGroup::factory()->create();
    signInCustomer($this, makeCustomer(['customer_group_id' => $group->id]));
    $page = Page::factory()->create(['visible_group_ids' => [$group->id], 'blocks' => faqBlocks()]);

    $html = $this->get($page->url())->assertOk()->assertSee('noindex', false)->assertSee('Как доставить?')->getContent();

    expect(jsonLdOf($html, 'FAQPage'))->toBe([]);
});

it('adds no FAQPage inside Telegram (PB-14)', function (): void {
    // The Mini App layout prints no JSON-LD itself, so the builder is asked directly.
    $builder = app(SeoBuilder::class);
    $meta = $builder->page('Страница', null, null, null, 'https://example.ru/page/a');
    $items = [['question' => 'Q', 'answer' => 'A']];

    expect($builder->withFaq($meta, $items)->jsonLd)->toHaveCount(count($meta->jsonLd) + 1);

    app('session.store')->put(TelegramMode::SESSION_KEY, true);

    expect($builder->withFaq($meta, $items))->toBe($meta);
});

it('keeps the cached blocks of one customer group away from another (PB-05, PB-09)', function (): void {
    Product::factory()->featured()->create(['name' => 'Розничный секрет']);
    $blocks = [homeBlock('products', ['source' => 'hits'])];
    $page = Page::factory()->create(['blocks' => $blocks]);
    $group = CustomerGroup::factory()->create(['visible_sections' => []]);

    $this->get($page->url())->assertSee('Розничный секрет');
    signInCustomer($this, makeCustomer(['customer_group_id' => $group->id]));
    nextRequest();
    $this->get($page->url())->assertOk()->assertDontSee('Розничный секрет');
});

it('renders page blocks fresh in a theme preview and stores nothing (PB-05, TH-30)', function (): void {
    $page = Page::factory()->create(['blocks' => [homeBlock('text', ['content' => '<p>из блока</p>'])]]);

    $this->actingAs(staffWith(['dashboard.view', 'settings.appearance.update']))
        ->withSession([ThemePreview::SESSION_KEY => ['theme_id' => 'monohrom', 'overrides' => []]])
        ->get($page->url())->assertOk()->assertSee('из блока');

    expect(array_filter(array_keys(invade(Cache::store()->getStore())->storage), fn (string $key): bool => str_starts_with($key, 'blocks:')))->toBe([]);
});

it('shows no blocks on the indexed page of one characteristic value (PB-04, FL-14)', function (): void {
    attrMigrated();
    $category = Category::factory()->create(['blocks_top' => [homeBlock('text', ['content' => '<p>над товарами</p>'])], 'blocks_bottom' => faqBlocks()]);
    $material = facetAttr('material', AttributeType::List, ['name' => 'Материал', 'index_single_value' => true]);
    $cotton = facetValue($material, 'cotton', 'Хлопок', 1);
    facetSet($category, [$material]);
    facetProduct($category, [[$material, $cotton]]);

    $this->followingRedirects()->get(route('catalog.category', $category->slug).'?a[material][]=cotton')->assertOk()
        ->assertSee('Хлопок')->assertDontSee('над товарами')->assertDontSee('Как доставить?');
});

it('never adopts or deletes a file named by the request that the owner does not hold (PB-06)', function (): void {
    Storage::disk('public')->put('home/foreign-1600.webp', 'x');
    Storage::disk('public')->put('home/foreign-800.webp', 'x');
    $page = Page::factory()->create();
    $foreign = ['large' => 'home/foreign-1600.webp', 'small' => 'home/foreign-800.webp', 'width' => 1600, 'height' => 600];

    $saved = app(BlockSaver::class)->prepare(BlockPlace::Page, User::factory()->admin()->create(), [homeBlock('image', ['image' => $foreign, 'image_alt' => 'x'])], $page->blocks, 'data.blocks');
    app(BlockSaver::class)->deleteObsolete($saved, null);

    expect($saved[0]['data']['image'])->toBeNull();
    Storage::disk('public')->assertExists(['home/foreign-1600.webp', 'home/foreign-800.webp']);
});

it('drops a submitted html block on create without html_block.edit (PB-06)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'pages.view', 'pages.create']));

    Livewire::test(CreatePage::class)->fillForm([
        'title' => 'Новая с HTML',
        'blocks' => [homeBlock('html', ['html' => '<i>injected</i>']), homeBlock('text', ['content' => '<p>t</p>'])],
    ])->call('create')->assertHasNoFormErrors();

    expect(array_column(Page::query()->where('title', 'Новая с HTML')->sole()->blocks, 'type'))->toBe(['text']);
});

it('does not process an upload of a block type the place does not allow (PB-02)', function (): void {
    $path = UploadedFile::fake()->image('a.jpg', 100, 100)->storeAs('tmp/home-images', 'a.jpg', 'local');

    $saved = app(BlockSaver::class)->prepare(BlockPlace::CategoryBottom, User::factory()->admin()->create(), [homeBlock('banner', ['image_upload' => $path])], null, 'data.blocks_bottom');

    expect($saved)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('deletes the images processed for an owner whose save fails or halts (PB-06)', function (Closure $failure, ?string $thrown): void {
    $this->actingAs(User::factory()->admin()->create());
    $category = Category::factory()->create();
    Category::updating($failure);

    $test = Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])
        ->fillForm(['blocks_top' => [homeBlock('image', ['image_upload' => [UploadedFile::fake()->image('a.jpg', 900, 300)], 'image_alt' => 'x'])]]);

    $thrown === null ? $test->call('save') : expect(fn () => $test->call('save'))->toThrow($thrown);

    expect($category->refresh()->blocks_top)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'halt' => [fn () => throw new Halt, null],
    'error' => [fn () => throw new RuntimeException('boom'), RuntimeException::class],
]);

it('deletes the block images with their category (PB-06)', function (): void {
    Storage::disk('public')->put('home/c-1600.webp', 'x');
    Storage::disk('public')->put('home/c-800.webp', 'x');
    Storage::disk('public')->put('home/d-1600.webp', 'x');
    Storage::disk('public')->put('home/d-800.webp', 'x');
    $category = Category::factory()->create([
        'blocks_top' => [homeBlock('banner', ['image' => bannerImage('c')])],
        'blocks_bottom' => [homeBlock('image', ['image' => bannerImage('d')])],
    ]);

    $category->delete();

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('leaves category blocks alone when the Excel import updates a category (PB-08)', function (): void {
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
    $blocks = [homeBlock('text', ['content' => '<p>t</p>'])];
    $category = Category::factory()->create(['name' => 'Мебель', 'blocks_top' => $blocks, 'blocks_bottom' => $blocks]);

    ImportHarness::run(ImportHarness::analyzed(ImportFiles::xlsx([
        'Товары' => [['Артикул', 'Название', 'Категория', 'Цена'], ['A-1', 'Стол', 'Мебель', '100']],
        'Категории' => [['Путь', 'Описание'], ['Мебель', '<p>Новое</p>']],
    ])));

    expect($category->refresh()->description)->toBe('<p>Новое</p>')
        ->and($category->blocks_top)->toEqual($blocks)
        ->and($category->blocks_bottom)->toEqual($blocks);
});

// ------------------------------------------------------------------ IndexNow (FD-17)

it('queues a page or a category whose blocks alone changed (FD-17)', function (): void {
    $page = Page::factory()->create();
    $category = Category::factory()->create();
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => str_repeat('a', 32)]);
    $block = [homeBlock('text', ['content' => '<p>новое</p>'])];

    $page->update(['blocks' => $block]);
    $category->update(['blocks_bottom' => $block]);
    expect(IndexNowUrl::query()->pluck('path')->sort()->values()->all())->toBe(['/catalog/'.$category->slug, '/page/'.$page->slug]);

    IndexNowUrl::query()->delete();
    $page->refresh()->update(['blocks' => $block]);
    $category->refresh()->update(['blocks_bottom' => $block]);
    expect(IndexNowUrl::query()->count())->toBe(0);
});

/** @return array{0: Page, 1: list<string>} a page with one stored image block and its files */
function pageWithImage(): array
{
    Storage::disk('public')->put('home/old-1600.webp', 'x');
    Storage::disk('public')->put('home/old-800.webp', 'x');

    return [Page::factory()->create(['blocks' => [homeBlock('image', ['image' => bannerImage('old'), 'image_alt' => 'x'])]]), ['home/old-1600.webp', 'home/old-800.webp']];
}

/** @param  array<int|string, mixed>|null  $blocks */
function assertBlockFilesExist(?array $blocks): void
{
    foreach (app(HomeImages::class)->images($blocks ?? []) as $image) {
        Storage::disk('public')->assertExists([$image['large'], $image['small']]);
    }
}

/** Opens the editor of the owner and adds a second image block with a new upload. */
function addImageBlock(string $screen, Page|Category $owner, string $field): Testable
{
    $test = Livewire::test($screen, ['record' => $owner->getRouteKey()]);
    $blocks = array_values($test->get('data.'.$field) ?? []);
    $blocks[] = homeBlock('image', ['image_upload' => [UploadedFile::fake()->image('new.jpg', 900, 300)], 'image_alt' => 'y']);

    return $test->fillForm([$field => $blocks]);
}

it('keeps the stored images and drops only the new ones when the save fails after the update (PB-06)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    [$page, $old] = pageWithImage();
    Page::updated(fn () => throw new RuntimeException('boom'));

    $test = addImageBlock(EditPage::class, $page, 'blocks');
    expect(fn () => $test->call('save'))->toThrow(RuntimeException::class);

    expect($page->refresh()->blocks)->toHaveCount(1);
    assertBlockFilesExist($page->blocks);
    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing($old);
});

it('keeps the files the row references when something fails after the commit (PB-06)', function (string $screen, string $model, string $field): void {
    $this->actingAs(User::factory()->admin()->create());
    $owner = $model::factory()->create();
    $model::updated(fn () => DB::afterCommit(fn () => throw new RuntimeException('late')));

    $test = addImageBlock($screen, $owner, $field);
    expect(fn () => $test->call('save'))->toThrow(RuntimeException::class);

    expect($owner->refresh()->{$field})->toHaveCount(1)
        ->and(Storage::disk('public')->allFiles())->toHaveCount(2);
    assertBlockFilesExist($owner->{$field});
})->with([
    'page' => [EditPage::class, Page::class, 'blocks'],
    'category' => [EditCategory::class, Category::class, 'blocks_top'],
]);

it('lets a halted save be repeated with the same upload, which is deleted only then (PB-06)', function (string $screen, string $model, string $field, bool $create): void {
    $this->actingAs(User::factory()->admin()->create());
    $owner = $create ? null : $model::factory()->create();
    $halt = true;
    $stop = function () use (&$halt): void {
        if ($halt) {
            throw new Halt;
        }
    };
    $create ? $model::creating($stop) : $model::updating($stop);
    $title = $model === Page::class ? 'title' : 'name';
    $upload = [homeBlock('image', ['image_upload' => [UploadedFile::fake()->image('new.jpg', 900, 300)], 'image_alt' => 'y'])];

    $test = $create
        ? Livewire::test($screen)->fillForm([$title => 'Новый владелец', $field => $upload])->call('create')
        : addImageBlock($screen, $owner, $field)->call('save');

    expect($create ? $model::query()->where($title, 'Новый владелец')->count() : $owner->refresh()->{$field})->toBe($create ? 0 : null)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('local')->allFiles('tmp/home-images'))->toHaveCount(1);

    $halt = false;
    $test->call($create ? 'create' : 'save')->assertHasNoFormErrors();
    $owner = $create ? $model::query()->where($title, 'Новый владелец')->sole() : $owner->refresh();

    expect($owner->{$field})->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles('tmp/home-images'))->toBe([]);
    assertBlockFilesExist($owner->{$field});
})->with([
    'page' => [EditPage::class, Page::class, 'blocks', false],
    'category' => [EditCategory::class, Category::class, 'blocks_top', false],
    'new page' => [CreatePage::class, Page::class, 'blocks', true],
    'new category' => [CreateCategory::class, Category::class, 'blocks_top', true],
]);

it('deletes the replaced images when something fails after the commit (PB-06)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    [$page, $old] = pageWithImage();
    Page::updated(fn () => DB::afterCommit(fn () => throw new RuntimeException('late')));

    $test = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['blocks' => [homeBlock('text', ['content' => '<p>t</p>'])]]);
    expect(fn () => $test->call('save'))->toThrow(RuntimeException::class);

    Storage::disk('public')->assertMissing($old);
});

it('deletes only the temporary files of the upload fields (PB-06)', function (): void {
    Storage::disk('local')->put('tmp/home-images/a.jpg', 'x');
    Storage::disk('local')->put('tmp/home-images/b.jpg', 'x');
    Storage::disk('local')->put('tmp/home-images/c.jpg', 'x');

    app(HomeImages::class)->deleteUploads([homeBlock('slider', [
        'slides' => [['image_upload' => ['k' => 'tmp/home-images/a.jpg'], 'title' => 'tmp/home-images/c.jpg']],
        'image_mobile_upload' => 'tmp/home-images/b.jpg',
    ])]);

    expect(Storage::disk('local')->allFiles('tmp/home-images'))->toBe(['tmp/home-images/c.jpg']);
});
