<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BN-07: in which bundles a product or a variant takes part. Asked before destructive changes of a component. Nothing
 * is queried while no bundle was ever saved.
 */
final class BundleGuard
{
    public function __construct(private readonly BundleFeatures $features) {}

    /**
     * Names with articles of the bundles that use any of the products.
     *
     * @param  list<int>  $productIds
     * @return list<string>
     */
    public function bundlesOfProducts(array $productIds, bool $onlyWithoutVariant = false): array
    {
        return $this->names(function ($query) use ($productIds, $onlyWithoutVariant): void {
            $query->whereIn('bi.product_id', $productIds);

            if ($onlyWithoutVariant) {
                $query->whereNull('bi.variant_id');
            }
        }, $productIds);
    }

    /**
     * @param  list<int>  $variantIds
     * @return list<string>
     */
    public function bundlesOfVariants(array $variantIds): array
    {
        return $this->names(function ($query) use ($variantIds): void {
            $query->whereIn('bi.variant_id', $variantIds);
        }, $variantIds);
    }

    /**
     * «Name (ART)» joined for a message.
     *
     * @param  list<string>  $names
     */
    public static function text(array $names): string
    {
        return implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? ' …' : '');
    }

    /**
     * @param  callable(Builder): void  $constrain
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function names(callable $constrain, array $ids): array
    {
        if ($ids === [] || ! $this->features->used()) {
            return [];
        }

        $query = DB::table('bundle_items as bi')->join('products as b', 'b.id', '=', 'bi.bundle_id');
        $constrain($query);

        return $query->orderBy('b.id')->distinct()->limit(20)->get(['b.id', 'b.name', 'b.sku'])
            ->map(fn (object $row): string => $row->name.' ('.$row->sku.')')
            ->all();
    }
}
