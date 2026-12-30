<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SkuMatch;

/**
 * The units named by the rows of a write request, found in two queries. Deleted ones are not found (API-09).
 */
final class ApiSkuIndex
{
    /**
     * @param  list<string>  $skus
     * @return array<string, array{product: int, variant: int|null}> by lower-cased sku
     */
    public function find(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        $found = [];

        foreach (SkuMatch::whereIn(Product::query(), 'sku', $skus)->get(['id', 'sku']) as $product) {
            $found[mb_strtolower($product->sku)] = ['product' => $product->id, 'variant' => null];
        }

        foreach (SkuMatch::whereIn(ProductVariant::query(), 'sku', $skus)->get(['id', 'product_id', 'sku']) as $variant) {
            $found[mb_strtolower($variant->sku)] = ['product' => $variant->product_id, 'variant' => $variant->id];
        }

        return $found;
    }

    /**
     * The sku of a row, as it is echoed and searched; null when the row has no usable one.
     */
    public static function skuOf(mixed $row): ?string
    {
        $sku = is_object($row) ? ($row->sku ?? null) : null;

        return is_string($sku) && $sku !== '' && mb_strlen($sku) <= 100 ? $sku : null;
    }

    /** The sku echoed for an invalid row. */
    public static function echoOf(mixed $row): string
    {
        $sku = is_object($row) ? ($row->sku ?? null) : null;

        return is_string($sku) ? mb_substr($sku, 0, 100) : '';
    }

    /**
     * Locks the unit of a row, card first, then variant (the order of StockService, 19.5); null when it is gone or was
     * renamed meanwhile. Must run inside a transaction.
     *
     * @param  array{product: int, variant: int|null}  $ids
     * @return array{product: Product, variant: ProductVariant|null}|null
     */
    public function lock(array $ids, string $sku): ?array
    {
        $product = Product::query()->whereKey($ids['product'])->lockForUpdate()->first();

        if ($product === null) {
            return null;
        }

        $variant = null;

        if ($ids['variant'] !== null) {
            $variant = ProductVariant::query()->whereKey($ids['variant'])->where('product_id', $product->id)->lockForUpdate()->first();

            if ($variant === null) {
                return null;
            }

            $variant->setRelation('product', $product);
        }

        return mb_strtolower(($variant ?? $product)->sku) === mb_strtolower($sku) ? ['product' => $product, 'variant' => $variant] : null;
    }
}
