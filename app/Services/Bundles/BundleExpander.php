<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\ProductKind;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * BN-34: reads the compositions before a transaction. A checkout queries nothing while bundles are off or none exists.
 */
final class BundleExpander
{
    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleLoader $loader,
    ) {}

    public function forCart(int $cartId): BundleExpansion
    {
        if (! $this->features->active()) {
            return new BundleExpansion;
        }

        // Every bundle of the cart gets a version, also one without rows.
        $versions = $this->versions(fn ($query) => $query->whereIn('id', fn ($sub) => $sub->select('product_id')->from('cart_items')->where('cart_id', $cartId)));

        return $versions === [] ? new BundleExpansion : new BundleExpansion($this->loader->rows(array_keys($versions)), $versions);
    }

    public function forProduct(Product $product): BundleExpansion
    {
        // Whatever the switches say: a bundle is never prepared for sale without its composition.
        if (! $product->isBundle()) {
            return new BundleExpansion;
        }

        $versions = $this->versions(fn ($query) => $query->whereKey($product->id));

        return new BundleExpansion($this->loader->rows([$product->id]), $versions);
    }

    /**
     * @param  callable(Builder<Product>): mixed  $constrain
     * @return array<int, int> composition version by bundle id
     */
    private function versions(callable $constrain): array
    {
        $query = Product::withTrashed()->where('kind', ProductKind::Bundle->value);
        $constrain($query);

        return $query->pluck('bundle_version', 'id')->map(fn (mixed $version): int => (int) $version)->all();
    }
}
