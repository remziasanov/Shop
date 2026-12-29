<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\AgeRestriction;
use App\Enums\AttributeType;
use App\Enums\SalesMode;
use App\Enums\StockMovementReason;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoLink;
use App\Services\Bundles\BundleGuard;
use App\Services\Catalog\AttributeMigrationState;
use App\Services\Catalog\AttributeService;
use App\Services\Media\ImageProcessor;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockJournal;
use App\Services\Stock\StockService;
use Throwable;

/**
 * Demo catalog for development and presentations (TZ stage 1): a 3-level Russian category tree,
 * about 50 fictional products and photos drawn with GD (no network).
 *
 * Demo data is recognisable by the `DEMO-` sku prefix and the `demo-` category slugs, so
 * {@see fresh()} never touches anything else, and {@see run()} is idempotent (updates by sku/slug).
 */
final class DemoCatalogSeeder
{
    public const SKU_PREFIX = 'DEMO-';

    public const SLUG_PREFIX = 'demo-';

    public const BRANDS = ['Acme', 'Nordika', 'Техномир', 'Домовик', 'Лесная Артель', 'Вектор', 'Северный Ветер'];

    public const COLORS = ['Белый', 'Чёрный', 'Серый', 'Бежевый', 'Синий', 'Зелёный', 'Графит'];

    /**
     * Category tree: key => [parent key, name, sales mode]. Parents are listed before children.
     *
     * @var array<string, array{0: string|null, 1: string, 2?: SalesMode}>
     */
    public const CATEGORIES = [
        'elektronika' => [null, 'Электроника'],
        'telefony' => ['elektronika', 'Телефоны'],
        'smartfony' => ['telefony', 'Смартфоны'],
        'chehly' => ['telefony', 'Чехлы и аксессуары'],
        'audio' => ['elektronika', 'Аудио'],
        'naushniki' => ['audio', 'Наушники'],
        'mebel' => [null, 'Мебель', SalesMode::Reservation],
        'gostinaya' => ['mebel', 'Гостиная'],
        'divany' => ['gostinaya', 'Диваны'],
        'kresla' => ['gostinaya', 'Кресла'],
        'spalnya' => ['mebel', 'Спальня'],
        'dom-i-sad' => [null, 'Дом и сад'],
        'kuhnya' => ['dom-i-sad', 'Кухня'],
        'posuda' => ['kuhnya', 'Посуда'],
        'sad' => ['dom-i-sad', 'Сад и огород'],
    ];

    /**
     * Products: [category key, name, base price (rubles), material].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    public const PRODUCTS = [
        ['elektronika', 'Портативная зарядная станция 300 Вт', '18990', 'Пластик'],
        ['telefony', 'Кнопочный телефон Классика Duo', '2490', 'Пластик'],
        ['telefony', 'Радиотелефон DECT с автоответчиком', '3290', 'Пластик'],
        ['smartfony', 'Смартфон Орион X1 128 ГБ', '24990', 'Стекло, алюминий'],
        ['smartfony', 'Смартфон Орион X1 Pro 256 ГБ', '34990', 'Стекло, алюминий'],
        ['smartfony', 'Смартфон Вега Lite 64 ГБ', '11990', 'Пластик'],
        ['smartfony', 'Смартфон Вега Max 6.8"', '19990', 'Стекло'],
        ['smartfony', 'Смартфон Квант 5G 128 ГБ', '27490', 'Стекло, металл'],
        ['smartfony', 'Смартфон Комета Mini', '9490', 'Пластик'],
        ['chehly', 'Чехол-книжка Нордика для Орион X1', '890', 'Экокожа'],
        ['chehly', 'Силиконовый чехол прозрачный', '390', 'Силикон'],
        ['chehly', 'Защитное стекло 9H', '490', 'Стекло'],
        ['chehly', 'Беспроводная зарядка 15 Вт', '1990', 'Пластик'],
        ['audio', 'Портативная колонка Бас-Мини', '3490', 'Ткань, пластик'],
        ['audio', 'Саундбар Кинозал 2.1', '12990', 'Дерево, ткань'],
        ['naushniki', 'Наушники беспроводные Тишина ANC', '7990', 'Пластик'],
        ['naushniki', 'Наушники-вкладыши Капля', '1990', 'Силикон'],
        ['naushniki', 'Наушники полноразмерные Студия', '5490', 'Экокожа'],
        ['naushniki', 'Гарнитура игровая Арена', '4290', 'Пластик, металл'],
        ['divany', 'Диван прямой Берген трёхместный', '45990', 'Велюр'],
        ['divany', 'Диван угловой Осло с оттоманкой', '68990', 'Рогожка'],
        ['divany', 'Диван-кровать Тюмень', '32990', 'Микрофибра'],
        ['divany', 'Софа Лофт раскладная', '28990', 'Экокожа'],
        ['divany', 'Диван двухместный Мини', '21990', 'Велюр'],
        ['kresla', 'Кресло Скандик с подлокотниками', '14990', 'Ткань, дуб'],
        ['kresla', 'Кресло-качалка Берёзка', '12490', 'Берёза'],
        ['kresla', 'Кресло-мешок Груша XL', '4990', 'Ткань'],
        ['kresla', 'Кресло офисное Эргон', '9990', 'Сетка, металл'],
        ['kresla', 'Кресло Честер классическое', '31990', 'Экокожа'],
        ['gostinaya', 'Журнальный столик Круг', '5990', 'Дерево, металл'],
        ['gostinaya', 'ТВ-тумба Линия 160 см', '11990', 'ЛДСП'],
        ['spalnya', 'Кровать двуспальная Норд 160x200', '29990', 'Массив сосны'],
        ['spalnya', 'Матрас ортопедический Комфорт', '17990', 'Пенополиуретан'],
        ['spalnya', 'Комод Бриз 4 ящика', '13490', 'МДФ'],
        ['spalnya', 'Шкаф-купе Горизонт 200 см', '38990', 'ЛДСП, зеркало'],
        ['kuhnya', 'Набор кухонных ножей Шеф (5 предметов)', '3990', 'Сталь'],
        ['kuhnya', 'Разделочная доска Бук', '890', 'Бук'],
        ['kuhnya', 'Электрочайник Закипай 1.7 л', '2290', 'Нержавеющая сталь'],
        ['posuda', 'Сервиз столовый Лазурь на 6 персон', '5990', 'Фарфор'],
        ['posuda', 'Сковорода Чугунок 26 см', '2490', 'Чугун'],
        ['posuda', 'Набор кастрюль Домашний (3 шт.)', '6490', 'Нержавеющая сталь'],
        ['posuda', 'Кружка керамическая Утро', '390', 'Керамика'],
        ['posuda', 'Термос Путник 1 л', '1790', 'Нержавеющая сталь'],
        ['posuda', 'Набор стаканов Грани (6 шт.)', '1290', 'Стекло'],
        ['sad', 'Садовая лейка Дождик 10 л', '690', 'Пластик'],
        ['sad', 'Набор садовых инструментов Огородник', '2790', 'Сталь'],
        ['sad', 'Шезлонг складной Дача', '4490', 'Металл, ткань'],
        ['sad', 'Мангал стальной Угольки', '5290', 'Сталь'],
        ['sad', 'Садовые качели Лето двухместные', '19990', 'Металл'],
        ['sad', 'Теплица Урожай 3x4 м', '24990', 'Поликарбонат'],
    ];

    /** Indexes (0-based) of products shown as "price on request". */
    public const PRICE_ON_REQUEST = [20, 47];

    /**
     * Products with an own age restriction (AG-01), by product index: a gaming headset (16+) and a knife set (18+),
     * so the age gate and the «16+/18+» badges have something to show in the demo.
     */
    public const AGE_RESTRICTED = [18 => AgeRestriction::Age16, 35 => AgeRestriction::Age18];

    public function __construct(
        private readonly ImageProcessor $images,
        private readonly DemoImageDrawer $drawer = new DemoImageDrawer,
        private readonly ?DemoWholesaleSeeder $wholesaleSeeder = null,
    ) {}

    /**
     * Create or update the demo data.
     *
     * @param  int|null  $limit  only the first N products (categories are always created)
     * @return array{categories_created: int, categories_updated: int, products_created: int, products_updated: int, images_created: int, images_skipped: int, wholesale_prices: int, variants: int, promo: int, filters: int, warnings: list<string>, certificate_codes?: list<string>}
     */
    public function run(bool $withImages = true, ?int $limit = null): array
    {
        // NF-114: every journal row the demo data causes says so in its comment.
        return app(StockJournal::class)->during(
            (new StockContext)->withComment('demo'),
            fn (): array => $this->seed($withImages, $limit),
        );
    }

    /**
     * @return array{categories_created: int, categories_updated: int, products_created: int, products_updated: int, images_created: int, images_skipped: int, wholesale_prices: int, variants: int, promo: int, filters: int, warnings: list<string>, certificate_codes?: list<string>}
     */
    private function seed(bool $withImages, ?int $limit): array
    {
        $report = [
            'categories_created' => 0,
            'categories_updated' => 0,
            'products_created' => 0,
            'products_updated' => 0,
            'images_created' => 0,
            'images_skipped' => 0,
            'wholesale_prices' => 0,
            'variants' => 0,
            'promo' => 0,
            'filters' => 0,
            'warnings' => [],
        ];

        $categories = $this->seedCategories($report);

        foreach (self::PRODUCTS as $index => $row) {
            if ($limit !== null && $index >= $limit) {
                break;
            }

            $sku = self::sku($index);

            try {
                $product = $this->seedProduct($index, $row, $categories[$row[0]], $report);

                if ($withImages) {
                    $this->seedImages($product, $index, $report);
                }
            } catch (Throwable $e) {
                $report['warnings'][] = $sku.': '.$e->getMessage();
            }
        }

        // Version 2.0 data (wholesale prices, variants, filters, promo) only with the whole catalog.
        if ($limit === null) {
            try {
                $extra = ($this->wholesaleSeeder ?? app(DemoWholesaleSeeder::class))->run($categories, $report);

                foreach ($extra as $offset => $product) {
                    if ($withImages) {
                        $this->seedImages($product, 100 + $offset, $report);
                    }
                }
            } catch (Throwable $e) {
                $report['warnings'][] = 'v2: '.$e->getMessage();
            }

            try {
                app(DemoFeatureSeeder::class)->run();
                // Before the requests: one of them buys a bundle.
                app(DemoBundleSeeder::class)->run();
                array_push($report['warnings'], ...app(DemoOrderSeeder::class)->run());
            } catch (Throwable $e) {
                $report['warnings'][] = 'v3.1: '.$e->getMessage();
            }

            try {
                // After the requests: the «bought» mark of a review comes from a completed one.
                app(DemoReviewSeeder::class)->run();
                app(DemoDiscountSeeder::class)->run();
                app(DemoContentSeeder::class)->run($withImages);
                app(DemoMarketingSeeder::class)->run();
                // After the requests: returns come from completed ones.
                array_push($report['warnings'], ...app(DemoWarehouseSeeder::class)->run());
                array_push($report['warnings'], ...app(DemoDeliverySeeder::class)->run());
                $loyalty = app(DemoLoyaltySeeder::class)->run();
                array_push($report['warnings'], ...$loyalty['warnings']);
                $report['certificate_codes'] = $loyalty['codes'];
                app(DemoSecuritySeeder::class)->run();
                app(DemoAutomationSeeder::class)->run();
                app(DemoContractSeeder::class)->run();
                app(DemoCreditSeeder::class)->run();
                // After the contract seeder: the companies belong to its wholesale customer.
                app(DemoCompanySeeder::class)->run();
            } catch (Throwable $e) {
                $report['warnings'][] = 'v3.2: '.$e->getMessage();
            }
        }

        return $report;
    }

    /**
     * Delete demo products (permanently, with photos) and the demo categories that became empty.
     *
     * @return array{products: int, categories: int}
     */
    public function fresh(): array
    {
        $products = 0;
        $categories = 0;

        // Before the products: the demo requests refer to them; the returns before the requests (RT-21).
        app(DemoWarehouseSeeder::class)->fresh();
        app(DemoOrderSeeder::class)->fresh();
        // After the requests (they hold a certificate), before the marketing data (it removes demo customers).
        app(DemoLoyaltySeeder::class)->fresh();
        // The rules point at demo categories; the demo reviews go with the demo products (cascade).
        app(DemoDiscountSeeder::class)->fresh();
        app(DemoContentSeeder::class)->fresh();
        app(DemoMarketingSeeder::class)->fresh();
        app(DemoDeliverySeeder::class)->fresh();
        app(DemoSecuritySeeder::class)->fresh();
        app(DemoAutomationSeeder::class)->fresh();
        app(DemoCreditSeeder::class)->fresh();
        // Before the contract seeder: it removes the owner of the demo companies.
        app(DemoCompanySeeder::class)->fresh();
        app(DemoContractSeeder::class)->fresh();
        $demoBundles = Product::withTrashed()->whereIn('sku', [DemoBundleSeeder::SET_SKU, DemoBundleSeeder::PACK_SKU, DemoBundleSeeder::CHOICE_SKU])->count();
        app(DemoBundleSeeder::class)->fresh();
        $products += $demoBundles;

        Product::withTrashed()->where('sku', 'like', self::SKU_PREFIX.'%')->each(function (Product $product) use (&$products): void {
            // BN-07: a component of the owner's own bundle stays.
            if (app(BundleGuard::class)->bundlesOfProducts([$product->id]) !== []) {
                return;
            }

            $product->forceDelete();
            $products++;
        });

        $slugs = [
            ...array_map(fn (string $key): string => self::SLUG_PREFIX.$key, array_keys(self::CATEGORIES)),
            DemoWholesaleSeeder::WHOLESALE_CATEGORY,
            DemoWholesaleSeeder::APPAREL_CATEGORY,
        ];

        // The promo link goes first (it points at a demo product); a code that was used stays, as it is history.
        PromoLink::query()->where('slug', DemoWholesaleSeeder::PROMO_LINK)->delete();

        try {
            PromoCode::query()->where('code', DemoWholesaleSeeder::PROMO_CODE)->delete();
        } catch (Throwable) {
            // Used by an order: keep it.
        }

        // Deepest first, so parents are empty by the time they are reached.
        $demo = Category::query()->whereIn('slug', $slugs)->orderByDesc('depth')->get();

        foreach ($demo as $category) {
            try {
                $category->delete();
                $categories++;
            } catch (Throwable) {
                // Still holds non-demo products or subcategories: leave it alone.
            }
        }

        return ['products' => $products, 'categories' => $categories];
    }

    public static function sku(int $index): string
    {
        return self::SKU_PREFIX.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, int> category key => id
     */
    private function seedCategories(array &$report): array
    {
        $ids = [];
        $order = 0;

        foreach (self::CATEGORIES as $key => $definition) {
            $category = Category::query()->firstOrNew(['slug' => self::SLUG_PREFIX.$key]);
            $isNew = ! $category->exists;

            $category->fill([
                'parent_id' => $definition[0] !== null ? $ids[$definition[0]] : null,
                'name' => $definition[1],
                'description' => '<p>Демонстрационная категория «'.$definition[1].'».</p>',
                'is_active' => true,
                'sales_mode' => $definition[2] ?? null,
                'sort_order' => $order++,
            ]);
            $category->save();

            $ids[$key] = $category->id;
            $report[$isNew ? 'categories_created' : 'categories_updated']++;
        }

        return $ids;
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string}  $row
     * @param  array<string, mixed>  $report
     */
    private function seedProduct(int $index, array $row, int $categoryId, array &$report): Product
    {
        [, $name, $price, $material] = $row;

        $brand = self::BRANDS[$index % count(self::BRANDS)];
        $product = Product::withTrashed()->firstOrNew(['sku' => self::sku($index)]);
        $isNew = ! $product->exists;

        $onSale = $index % 6 === 2;
        $stock = match (true) {
            $index % 9 === 0 => 0,
            $index % 11 === 0 => null,
            default => ($index * 7) % 40 + 3,
        };

        $product->fill([
            'category_id' => $categoryId,
            'name' => $name,
            'brand' => $brand,
            'short_description' => $name.' от бренда '.$brand.': надёжно, удобно и по честной цене.',
            'description' => '<p><strong>'.e($name).'</strong> — демонстрационный товар бренда '.e($brand).'.</p>'
                .'<ul><li>Материал: '.e($material).'</li><li>Гарантия производителя</li><li>Быстрая доставка по городу</li></ul>'
                .'<p>Описание выдумано для демонстрации витрины и не относится к реальным товарам.</p>',
            'base_price' => number_format((float) $price, 2, '.', ''),
            'compare_at_price' => $onSale ? bcmul(number_format((float) $price, 2, '.', ''), '1.20', 2) : null,
            'price_on_request' => in_array($index, self::PRICE_ON_REQUEST, true),
            'unit' => 'шт',
            'is_active' => true,
            'is_featured' => $index % 7 === 0,
            'is_new' => $index % 5 === 1,
            'age_restriction' => (self::AGE_RESTRICTED[$index] ?? null)?->value,
            'sort_order' => $index,
        ]);

        // Characteristics live in the tables once the migration from JSON is finished (FL-04, also on a fresh shop):
        // then they are written through the tables, otherwise as v1 JSON for the migration to pick up.
        $characteristics = [
            'Цвет' => self::COLORS[$index % count(self::COLORS)],
            'Материал' => $material,
            'Размер' => 'M'.(($index % 4) + 1),
            'Гарантия' => (($index % 3) + 1).' '.(($index % 3) === 0 ? 'год' : 'года'),
        ];
        $migrated = app(AttributeMigrationState::class)->isMigrated();

        if (! $migrated) {
            $product->setAttribute('attributes', array_map(fn (string $name, string $value): array => ['name' => $name, 'value' => $value], array_keys($characteristics), $characteristics));
        }

        if ($product->trashed()) {
            $product->restore();
        }

        $product->save();

        // SJ-08: stock is written by StockService only.
        if (! $product->has_variants) {
            app(StockService::class)->setStock($product, $stock, StockContext::because($isNew ? StockMovementReason::Initial : StockMovementReason::Manual));
        }

        if ($migrated) {
            $this->writeCharacteristics($product, $characteristics);
        }

        $report[$isNew ? 'products_created' : 'products_updated']++;

        return $product;
    }

    /**
     * Writes the characteristics through the attribute tables (list attributes are created on first use).
     *
     * @param  array<string, string>  $characteristics  attribute name => value
     */
    private function writeCharacteristics(Product $product, array $characteristics): void
    {
        $service = app(AttributeService::class);
        $items = [];

        foreach ($characteristics as $name => $value) {
            $existing = Attribute::query()->where('name', $name)->get();

            // The shop owner may already have a characteristic of that name with another type (a number «Размер»):
            // it is theirs, the demo data leaves it alone instead of failing on a value of the wrong type.
            if ($existing->isNotEmpty() && ! $existing->contains(fn (Attribute $candidate): bool => $candidate->type === AttributeType::List)) {
                continue;
            }

            // Filterable like the same characteristics coming out of the JSON migration (few short values per list).
            $attribute = $existing->first(fn (Attribute $candidate): bool => $candidate->type === AttributeType::List)
                ?? $service->createAttribute(['name' => $name, 'type' => AttributeType::List, 'is_filterable' => true]);
            $items[] = ['attribute_id' => $attribute->id, 'values' => $value];
        }

        $service->setProductValues($product, $items, false, false);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function seedImages(Product $product, int $index, array &$report): void
    {
        $count = ($index % 3) + 1;
        $existing = $product->images()->pluck('source_hash')->all();

        for ($n = 1; $n <= $count; $n++) {
            $hash = sha1('demo:'.$product->sku.':'.$n);

            if (in_array($hash, $existing, true)) {
                $report['images_skipped']++;

                continue;
            }

            $file = $this->drawer->draw($product->sku, $n);

            try {
                $this->images->attachToProduct($product, $file, null, $hash, deleteSource: true);
                $report['images_created']++;
            } finally {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
}
