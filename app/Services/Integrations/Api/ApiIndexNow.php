<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Services\Access\CatalogAccess;
use App\Services\Seo\IndexNowQueue;

/**
 * API-09, FD-19: the pages of the products a write changed that the guest sees go to IndexNow, as after an import.
 */
final class ApiIndexNow
{
    public function __construct(private readonly IndexNowQueue $queue, private readonly CatalogAccess $catalog) {}

    /**
     * @param  list<int>  $productIds
     */
    public function queue(array $productIds): void
    {
        if ($productIds === [] || ! $this->queue->enabled()) {
            return;
        }

        $access = $this->catalog->guest();

        if (! $access->allowsSection(StorefrontSection::Catalog)) {
            return;
        }

        $query = Product::query()->active()->whereIn('products.id', array_values(array_unique($productIds)));
        $access->applyToProducts($query);

        $this->queue->add($query->get(['id', 'slug'])->map(fn (Product $product): string => route('product.show', $product->slug, false))->values()->all());
    }
}
