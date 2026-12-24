<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\BlockPlace;
use App\Enums\BlogPostStatus;
use App\Enums\CatalogSort;
use App\Enums\CollectionMode;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use App\Services\Blocks\BlockSchema;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\CollectionFilter;
use App\Services\Collections\CollectionRules;
use App\Services\Media\ImageProcessor;

/**
 * Demo content of version 3.2 (NF-105): three rubrics, six articles (published, one scheduled, one draft), four
 * switched-off collections, a page with blocks and a block below the products of a demo category. No switch is touched
 * and nothing is sent: the rows are written without model events, so no IndexNow address, journal row or sitemap job
 * appears. Every record has the `demo-` slug prefix; a record that exists is left alone, `shop:demo --fresh` removes
 * them.
 */
final class DemoContentSeeder
{
    public const SLUG_PREFIX = 'demo-';

    public const PAGE_SLUG = 'demo-voprosy-i-otvety';

    public const BLOCK_CATEGORY = 'demo-posuda';

    private const COLLECTIONS = ['podarki-do-3000', 'novinki-mesyaca', 'rasprodazha', 'vybor-redakcii'];

    /** @var array<string, string> slug suffix => name */
    private const RUBRICS = ['sovety' => 'Советы', 'obzory' => 'Обзоры', 'novosti' => 'Новости магазина'];

    /**
     * slug suffix => [rubric, title, days from now (null = draft), has product and question blocks].
     *
     * @var array<string, array{0: string, 1: string, 2: int|null, 3: bool}>
     */
    private const ARTICLES = [
        'kak-vybrat-smartfon' => ['sovety', 'Как выбрать смартфон', -20, true],
        'uhod-za-posudoy' => ['sovety', 'Как ухаживать за посудой', -12, true],
        'obzor-naushnikov' => ['obzory', 'Обзор наушников этой осени', -6, false],
        'novyy-razdel' => ['novosti', 'В магазине появился блог', -2, false],
        'skoro-novinki' => ['novosti', 'Скоро новинки для сада', 7, false],
        'chernovik-idei' => ['obzory', 'Идеи подарков', null, false],
    ];

    public function __construct(
        private readonly DemoImageDrawer $drawer,
        private readonly ImageProcessor $images,
        private readonly BlockSchema $schema,
    ) {}

    public function run(bool $withImages = true): void
    {
        $products = Product::query()->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')->active()->orderBy('sku')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($products === []) {
            return;
        }

        $created = 0;
        $rubrics = [];
        $order = 0;

        foreach (self::RUBRICS as $key => $name) {
            $rubric = BlogRubric::query()->where('slug', self::SLUG_PREFIX.$key)->first();

            if ($rubric === null) {
                $rubric = BlogRubric::withoutEvents(fn (): BlogRubric => BlogRubric::query()->create([
                    'name' => $name,
                    'slug' => self::SLUG_PREFIX.$key,
                    'description' => 'Демонстрационная рубрика.',
                    'is_active' => true,
                    'sort_order' => $order,
                ]));
                $created++;
            }

            $rubrics[$key] = $rubric->id;
            $order++;
        }

        foreach (self::ARTICLES as $key => [$rubric, $title, $days, $blocks]) {
            if (BlogPost::query()->where('slug', self::SLUG_PREFIX.$key)->exists()) {
                continue;
            }

            $this->article(self::SLUG_PREFIX.$key, $rubrics[$rubric], $title, $days, $blocks ? $this->articleBlocks($products, $created) : null, $withImages);
            $created++;
        }

        $created += $this->collections($products);
        $created += $this->pageBlocks();

        if ($created > 0) {
            CatalogVersion::bump();
        }
    }

    public function fresh(): void
    {
        // Exactly the addresses the seeder creates: the owner's own records may start with «demo-» too.
        $slugs = fn (array $keys): array => array_map(fn (string $key): string => self::SLUG_PREFIX.$key, $keys);

        foreach ([
            BlogPost::class => $slugs(array_keys(self::ARTICLES)),
            BlogRubric::class => $slugs(array_keys(self::RUBRICS)),
            Collection::class => $slugs(self::COLLECTIONS),
            Page::class => [self::PAGE_SLUG],
        ] as $model => $own) {
            foreach ($model::query()->whereIn('slug', $own)->get() as $record) {
                $record->delete();
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>|null  $blocks
     */
    private function article(string $slug, int $rubricId, string $title, ?int $days, ?array $blocks, bool $withImages): void
    {
        $cover = null;

        if ($withImages) {
            $file = $this->drawer->draw($slug, 1, 1600, 900);

            try {
                $cover = $this->images->processBlogImage($file);
            } finally {
                @unlink($file);
            }
        }

        $at = $days === null ? null : now()->addDays($days);

        BlogPost::withoutEvents(fn (): bool => (new BlogPost)->forceFill([
            'rubric_id' => $rubricId,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => 'Демонстрационная статья: пример анонса в ленте.',
            'content' => '<p>Это демонстрационный текст статьи. Замените его своим.</p><h2>Подзаголовок</h2><p>Товары и вопросы добавляются блоками после текста.</p>',
            'blocks' => $blocks,
            'cover_path' => $cover['path'] ?? null,
            'cover_width' => $cover['width'] ?? null,
            'cover_height' => $cover['height'] ?? null,
            'cover_alt' => $cover === null ? null : $title,
            'status' => $at === null ? BlogPostStatus::Draft : BlogPostStatus::Published,
            'published_at' => $at,
            // Past articles count as announced; the scheduled one is left for `shop:content`.
            'announced_at' => $at !== null && $at->isPast() ? $at : null,
        ])->save());
    }

    /**
     * @param  list<int>  $products
     * @return list<array<string, mixed>>
     */
    private function articleBlocks(array $products, int $seed): array
    {
        return $this->schema->clean(BlockPlace::Article, [
            ['type' => 'products', 'data' => ['visible' => true, 'title' => 'Из статьи', 'source' => 'manual', 'product_ids' => array_slice($products, $seed % max(1, count($products) - 4), 4), 'limit' => 4]],
            $this->faq(),
        ]);
    }

    /** @return array{type: string, data: array<string, mixed>} */
    private function faq(): array
    {
        return ['type' => 'faq', 'data' => ['visible' => true, 'title' => 'Вопросы и ответы', 'json_ld' => true, 'items' => [
            ['question' => 'Как оформить заказ?', 'answer' => '<p>Добавьте товар в корзину и заполните форму заказа.</p>'],
            ['question' => 'Можно ли вернуть товар?', 'answer' => '<p>Да, по правилам, описанным на странице о возврате.</p>'],
        ]]];
    }

    /** @param  list<int>  $products */
    private function collections(array $products): int
    {
        $categoryIds = Category::query()->whereIn('slug', [DemoCatalogSeeder::SLUG_PREFIX.'dom-i-sad', DemoCatalogSeeder::SLUG_PREFIX.'chehly'])
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        [$gifts, $new, $sale, $editors] = self::COLLECTIONS;
        $list = [
            $gifts => ['Подарки до 3 000 ₽', new CollectionRules(categories: $categoryIds === [] ? null : $categoryIds, priceTo: 300000)],
            $new => ['Новинки месяца', new CollectionRules(newDays: 30)],
            $sale => ['Распродажа', new CollectionRules(discounted: true, inStock: true)],
            $editors => ['Выбор редакции', null],
        ];

        $created = 0;

        foreach ($list as $key => [$name, $rules]) {
            if (Collection::query()->where('slug', self::SLUG_PREFIX.$key)->exists()) {
                continue;
            }

            $collection = Collection::withoutEvents(fn (): Collection => Collection::query()->create([
                'name' => $name,
                'slug' => self::SLUG_PREFIX.$key,
                'summary' => 'Демонстрационная подборка, выключена.',
                'mode' => $rules === null ? CollectionMode::Manual : CollectionMode::Rules,
                'rules' => $rules?->toArray(),
                'default_sort' => $rules === null ? CollectionFilter::MANUAL_SORT : CatalogSort::Default->value,
                'is_active' => false,
                'sort_order' => $created,
            ]));

            if ($rules === null) {
                foreach (array_slice($products, 0, 8) as $position => $id) {
                    $collection->products()->attach($id, ['sort_order' => $position + 1]);
                }
            }

            $created++;
        }

        return $created;
    }

    /** Blocks of a page of its own and, only while it has none, below the products of a demo category. */
    private function pageBlocks(): int
    {
        $created = 0;

        if (! Page::query()->where('slug', self::PAGE_SLUG)->exists()) {
            $blocks = $this->schema->clean(BlockPlace::Page, [
                ['type' => 'advantages', 'data' => ['visible' => true, 'items' => [
                    ['icon' => 'truck', 'title' => 'Доставка', 'text' => 'Привезём удобным способом.'],
                    ['icon' => 'shield', 'title' => 'Гарантия', 'text' => 'Проверяем товар перед отправкой.'],
                ]]],
                $this->faq(),
            ]);

            Page::withoutEvents(fn (): Page => Page::query()->create([
                'title' => 'Вопросы и ответы (демо)',
                'slug' => self::PAGE_SLUG,
                'content' => '<p>Демонстрационная страница с блоками.</p>',
                'blocks' => $blocks,
                'is_active' => true,
            ]));
            $created++;
        }

        $category = Category::query()->where('slug', self::BLOCK_CATEGORY)->first();

        if ($category !== null && $category->blocks_top === null && $category->blocks_bottom === null) {
            Category::withoutEvents(fn (): bool => $category->forceFill(['blocks_bottom' => $this->schema->clean(BlockPlace::CategoryBottom, [$this->faq()])])->save());
            $created++;
        }

        return $created;
    }
}
