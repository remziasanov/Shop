<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\ProductRelationType;
use App\Enums\SalesMode;
use App\Enums\StockMovementReason;
use App\Enums\StockSubscriptionChannel;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockSubscription;
use App\Services\Catalog\ProductRelationService;
use App\Services\Search\SearchSynonymService;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use App\Settings\CatalogSettings;

/**
 * Demo data of version 3.1: a few manual product links, a synonym group and two «back in stock» requests for an
 * out-of-stock product (NF-72), and a product without a photo for the feed (NF-79). The rest of what the feed leaves out
 * comes from the other seeders: the wholesale category hidden from the guest, an 18+ product, an empty size of the T-shirt.
 * Nothing external is switched on. Idempotent; links, groups and products the owner has changed are left alone.
 */
final class DemoFeatureSeeder
{
    /** Index (0-based) in {@see DemoCatalogSeeder::PRODUCTS} of a product seeded with zero stock (the book case). */
    public const OUT_OF_STOCK_INDEX = 9;

    public const SYNONYMS = ['толстовка', 'худи', 'свитшот'];

    public const NO_PHOTO_SKU = DemoCatalogSeeder::SKU_PREFIX.'NOPHOTO';

    /**
     * Manual links: [product index, type, related indexes, both ways].
     *
     * @var list<array{0: int, 1: ProductRelationType, 2: list<int>, 3: bool}>
     */
    private const RELATIONS = [
        [9, ProductRelationType::BoughtTogether, [11], true],
        [10, ProductRelationType::BoughtTogether, [11, 12], false],
        [3, ProductRelationType::Similar, [4], true],
    ];

    public function __construct(
        private readonly ProductRelationService $relations,
        private readonly SearchSynonymService $synonyms,
        private readonly CatalogSettings $catalog,
    ) {}

    public function run(): void
    {
        foreach (self::RELATIONS as [$index, $type, $related, $bothWays]) {
            $product = $this->product($index);
            $ids = array_values(array_filter(array_map(fn (int $i): ?int => $this->product($i)?->id, $related)));

            if ($product !== null && $ids !== [] && $this->relations->relatedIds($product, $type) === []) {
                $this->relations->sync($product, $type, $ids, $bothWays);
            }
        }

        // Refused when one of the words is in a group already (the group of a previous run, or the owner's own).
        if ($this->synonyms->error(self::SYNONYMS) === null) {
            $this->synonyms->save(null, ['words' => self::SYNONYMS, 'is_active' => true]);
        }

        $this->seedSubscriptions();
        $this->seedProductWithoutPhoto();
    }

    /**
     * No photo is ever drawn for it: the feed counts it as skipped while «только товары с фото» is on (FD-07). The category
     * has no wholesale tiers, so a repeated run changes nothing.
     */
    private function seedProductWithoutPhoto(): void
    {
        $category = Category::query()->where('slug', DemoCatalogSeeder::SLUG_PREFIX.'audio')->first();

        if ($category === null) {
            return;
        }

        $product = Product::withTrashed()->firstOrCreate(
            ['sku' => self::NO_PHOTO_SKU],
            [
                'category_id' => $category->id,
                'name' => 'Подставка для наушников (без фото)',
                'brand' => 'Вектор',
                'short_description' => 'Демонстрационный товар без фотографии.',
                'base_price' => '590.00',
                'unit' => 'шт',
                'sales_mode' => SalesMode::Cart,
                'is_active' => true,
                'sort_order' => 220,
            ],
        );

        if ($product->wasRecentlyCreated) {
            app(StockService::class)->setStock($product, 15, StockContext::because(StockMovementReason::Initial));
        }
    }

    private function seedSubscriptions(): void
    {
        $product = $this->product(self::OUT_OF_STOCK_INDEX);

        if ($product === null || $product->stock_qty !== 0) {
            return;
        }

        foreach (['demo-buyer-1@example.com', 'demo-buyer-2@example.com'] as $email) {
            StockSubscription::query()->firstOrCreate(
                ['product_id' => $product->id, 'variant_id' => null, 'recipient_key' => StockSubscription::emailKey($email)],
                [
                    'channel' => StockSubscriptionChannel::Email,
                    'email' => $email,
                    'consent_at' => now(),
                    'expires_at' => now()->addDays($this->catalog->stock_subscription_ttl_days),
                    // On a live shop the requests are seeded already closed: a restock must not send letters to
                    // made-up addresses. Only a development machine shows them waiting.
                    'notified_at' => app()->environment('local', 'testing') ? null : now(),
                ],
            );
        }
    }

    private function product(int $index): ?Product
    {
        return Product::query()->where('sku', DemoCatalogSeeder::sku($index))->first();
    }
}
