<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\ProductRelationType;
use App\Enums\StockSubscriptionChannel;
use App\Models\Product;
use App\Models\StockSubscription;
use App\Services\Catalog\ProductRelationService;
use App\Services\Search\SearchSynonymService;
use App\Settings\CatalogSettings;

/**
 * Demo data of version 3.1 (NF-72): a few manual product links, a synonym group and two «back in stock» requests for an
 * out-of-stock product. Idempotent; links and groups the owner has changed are left alone.
 */
final class DemoFeatureSeeder
{
    /** Index (0-based) in {@see DemoCatalogSeeder::PRODUCTS} of a product seeded with zero stock (the book case). */
    public const OUT_OF_STOCK_INDEX = 9;

    public const SYNONYMS = ['толстовка', 'худи', 'свитшот'];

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
