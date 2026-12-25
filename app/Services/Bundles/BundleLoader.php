<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Models\BundleItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the compositions of any number of bundles with three queries: rows, products, variants (BN-11, BN-34).
 */
final class BundleLoader
{
    /**
     * @param  list<int>  $bundleIds
     * @param  array<int, list<BundleItem>>|null  $rows  rows already read, by bundle id
     * @return array<int, list<BundlePart>> by bundle id, in composition order (bundles without rows are absent)
     */
    public function parts(array $bundleIds, ?array $rows = null): array
    {
        if ($bundleIds === []) {
            return [];
        }

        $rows ??= $this->rows($bundleIds);
        [$variants, $labels] = $this->labelledVariants($this->variantIds($rows));

        return $this->assemble($rows, $this->products($this->productIds($rows)), $variants, $labels);
    }

    /**
     * @param  list<int>  $bundleIds
     * @return array<int, list<BundleItem>>
     */
    public function rows(array $bundleIds): array
    {
        $rows = [];

        foreach (BundleItem::query()->whereIn('bundle_id', array_values(array_unique($bundleIds)))->orderBy('bundle_id')->orderBy('sort_order')->orderBy('id')->get() as $row) {
            $rows[$row->bundle_id][] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<int, list<BundleItem>>  $rows
     * @return list<int>
     */
    public function productIds(array $rows): array
    {
        return array_values(array_unique(array_map(fn (BundleItem $row): int => $row->product_id, array_merge(...array_values($rows ?: [[]])))));
    }

    /**
     * @param  array<int, list<BundleItem>>  $rows
     * @return list<int>
     */
    public function variantIds(array $rows): array
    {
        return array_values(array_unique(array_filter(array_map(fn (BundleItem $row): ?int => $row->variant_id, array_merge(...array_values($rows ?: [[]]))))));
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Product>
     */
    public function products(array $ids): Collection
    {
        /** @var Collection<int, Product> $products */
        $products = $ids === [] ? new Collection : Product::withTrashed()->whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');

        return $products;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ProductVariant>
     */
    public function variants(array $ids): Collection
    {
        /** @var Collection<int, ProductVariant> $variants */
        $variants = $ids === [] ? new Collection : ProductVariant::withTrashed()->whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');

        return $variants;
    }

    /**
     * The variants with their labels in one query (a row per option value), so that a list of compositions costs the
     * same however many variants it names (NF-141).
     *
     * @param  list<int>  $ids
     * @return array{Collection<int, ProductVariant>, array<int, string>}
     */
    public function labelledVariants(array $ids): array
    {
        if ($ids === []) {
            return [new Collection, []];
        }

        $rows = DB::table('product_variants as v')
            ->leftJoin('product_variant_values as pvv', 'pvv.variant_id', '=', 'v.id')
            ->leftJoin('option_types as ot', 'ot.id', '=', 'pvv.option_type_id')
            ->leftJoin('option_values as ov', 'ov.id', '=', 'pvv.option_value_id')
            ->leftJoin('product_options as po', function ($join): void {
                $join->on('po.product_id', '=', 'v.product_id')->on('po.option_type_id', '=', 'pvv.option_type_id');
            })
            ->whereIn('v.id', $ids)
            ->orderBy('v.id')
            ->orderBy('po.sort_order')
            ->orderBy('pvv.option_type_id')
            ->get(['v.*', 'ot.name as label_type', 'ov.value as label_value']);

        $attributes = [];
        $pairs = [];

        foreach ($rows as $row) {
            $values = (array) $row;

            if ($values['label_type'] !== null) {
                $pairs[(int) $row->id][] = __('variants.label.pair', ['option' => $values['label_type'], 'value' => $values['label_value']]);
            }

            unset($values['label_type'], $values['label_value']);
            $attributes[(int) $row->id] = $values;
        }

        /** @var Collection<int, ProductVariant> $variants */
        $variants = ProductVariant::hydrate(array_values($attributes))->keyBy('id');

        return [$variants, array_map(fn (array $list): string => implode(__('variants.label.separator'), $list), $pairs)];
    }

    /**
     * Parts from rows and already read models (the locked ones at checkout).
     *
     * @param  array<int, list<BundleItem>>  $rows
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     * @param  \Illuminate\Support\Collection<int, ProductVariant>  $variants
     * @param  array<int, string>  $labels  by variant id
     * @return array<int, list<BundlePart>>
     */
    public function assemble(array $rows, \Illuminate\Support\Collection $products, \Illuminate\Support\Collection $variants, array $labels = []): array
    {
        $parts = [];

        foreach ($rows as $bundleId => $list) {
            foreach ($list as $position => $row) {
                $product = $products->get($row->product_id);
                $variant = $row->variant_id === null ? null : $variants->get($row->variant_id);

                if ($variant !== null && $product !== null) {
                    $variant->setRelation('product', $product);
                }

                $label = $row->variant_id === null ? null : ($labels[$row->variant_id] ?? null);
                $parts[$bundleId][] = new BundlePart($row->product_id, $row->variant_id, $row->qty, $position, $product, $variant, $label);
            }
        }

        return $parts;
    }
}
