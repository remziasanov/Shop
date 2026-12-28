<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceMode;
use App\Models\BundleItem;
use App\Models\BundleItemVariant;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the compositions of any number of bundles with three queries: rows, products, variants (BN-11, BN-34). With
 * choosable rows while the choice works (BN-60): the variants to choose from come with the variants of the same query,
 * the lists of the `list` rows with one more.
 */
final class BundleLoader
{
    public function __construct(private readonly BundleFeatures $features) {}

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
        [$variants, $labels, $axes] = $this->labelledVariants($this->variantIds($rows), $this->openProductIds($rows));

        return $this->assemble($rows, $this->products($this->productIds($rows)), $variants, $labels, $axes);
    }

    /**
     * @param  list<int>  $bundleIds
     * @param  bool|null  $lists  whether to read the lists of the `list` rows; null: only while the choice works
     * @return array<int, list<BundleItem>>
     */
    public function rows(array $bundleIds, ?bool $lists = null): array
    {
        $rows = [];

        foreach (BundleItem::query()->whereIn('bundle_id', array_values(array_unique($bundleIds)))->orderBy('bundle_id')->orderBy('sort_order')->orderBy('id')->get() as $row) {
            $rows[$row->bundle_id][] = $row;
        }

        if ($lists ?? $this->features->choiceAllowed()) {
            $this->readLists($rows);
        }

        return $rows;
    }

    /**
     * @param  array<int, list<BundleItem>>  $rows
     */
    private function readLists(array $rows): void
    {
        $listed = [];

        foreach (array_merge(...array_values($rows ?: [[]])) as $row) {
            if ($row->choice === BundleChoiceMode::List) {
                $row->choiceList = [];
                $listed[$row->id] = $row;
            }
        }

        if ($listed === []) {
            return;
        }

        foreach (BundleItemVariant::query()->whereIn('bundle_item_id', array_keys($listed))->orderBy('id')->get() as $entry) {
            $listed[$entry->bundle_item_id]->choiceList[] = $entry->variant_id;
        }
    }

    /**
     * Cards whose variants the buyer chooses from; none while the choice does not work (BN-60: no query then).
     *
     * @param  array<int, list<BundleItem>>  $rows
     * @return list<int>
     */
    public function openProductIds(array $rows): array
    {
        if (! $this->features->choiceAllowed()) {
            return [];
        }

        $ids = [];

        foreach (array_merge(...array_values($rows ?: [[]])) as $row) {
            if ($row->choice->isOpen()) {
                $ids[$row->product_id] = $row->product_id;
            }
        }

        return array_values($ids);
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
     * @param  list<int>  $openProductIds  cards whose active variants are read too (BN-60)
     * @return Collection<int, ProductVariant>
     */
    public function variants(array $ids, array $openProductIds = []): Collection
    {
        /** @var Collection<int, ProductVariant> $variants */
        $variants = $ids === [] && $openProductIds === [] ? new Collection : ProductVariant::withTrashed()
            ->where(function ($query) use ($ids, $openProductIds): void {
                $query->whereIn('id', $ids);

                if ($openProductIds !== []) {
                    $query->orWhere(fn ($open) => $open->whereIn('product_id', $openProductIds)->where('is_active', true)->whereNull('deleted_at'));
                }
            })
            ->orderBy('id')->get()->keyBy('id');

        return $variants;
    }

    /**
     * The variants with their labels in one query (a row per option value), so that a list of compositions costs the
     * same however many variants it names (NF-141).
     *
     * @param  list<int>  $ids
     * @param  list<int>  $openProductIds  cards whose active variants are read too (BN-60)
     * @return array{Collection<int, ProductVariant>, array<int, string>, array<int, string>} variants, labels, axes
     */
    public function labelledVariants(array $ids, array $openProductIds = []): array
    {
        if ($ids === [] && $openProductIds === []) {
            return [new Collection, [], []];
        }

        $rows = DB::table('product_variants as v')
            ->leftJoin('product_variant_values as pvv', 'pvv.variant_id', '=', 'v.id')
            ->leftJoin('option_types as ot', 'ot.id', '=', 'pvv.option_type_id')
            ->leftJoin('option_values as ov', 'ov.id', '=', 'pvv.option_value_id')
            ->leftJoin('product_options as po', function ($join): void {
                $join->on('po.product_id', '=', 'v.product_id')->on('po.option_type_id', '=', 'pvv.option_type_id');
            })
            ->where(function ($query) use ($ids, $openProductIds): void {
                $query->whereIn('v.id', $ids);

                if ($openProductIds !== []) {
                    $query->orWhere(fn ($open) => $open->whereIn('v.product_id', $openProductIds)->where('v.is_active', true)->whereNull('v.deleted_at'));
                }
            })
            ->orderBy('v.id')
            ->orderBy('po.sort_order')
            ->orderBy('pvv.option_type_id')
            ->get(['v.*', 'ot.name as label_type', 'ov.value as label_value']);

        $attributes = [];
        $pairs = [];
        $types = [];

        foreach ($rows as $row) {
            $values = (array) $row;

            if ($values['label_type'] !== null) {
                $pairs[(int) $row->id][] = __('variants.label.pair', ['option' => $values['label_type'], 'value' => $values['label_value']]);
                $types[(int) $row->id][] = (string) $values['label_type'];
            }

            unset($values['label_type'], $values['label_value']);
            $attributes[(int) $row->id] = $values;
        }

        /** @var Collection<int, ProductVariant> $variants */
        $variants = ProductVariant::hydrate(array_values($attributes))->keyBy('id');

        $join = fn (array $list): string => implode(__('variants.label.separator'), $list);

        return [$variants, array_map($join, $pairs), array_map($join, $types)];
    }

    /**
     * Parts from rows and already read models (the locked ones at checkout). A choosable row becomes an unresolved part
     * whose options are the allowed active variants of its card among `$variants` (BN-58).
     *
     * @param  array<int, list<BundleItem>>  $rows
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     * @param  \Illuminate\Support\Collection<int, ProductVariant>  $variants
     * @param  array<int, string>  $labels  by variant id
     * @param  array<int, string>  $axes  by variant id
     * @return array<int, list<BundlePart>>
     */
    public function assemble(array $rows, \Illuminate\Support\Collection $products, \Illuminate\Support\Collection $variants, array $labels = [], array $axes = []): array
    {
        $parts = [];
        $byProduct = null;

        foreach ($rows as $bundleId => $list) {
            foreach ($list as $position => $row) {
                $product = $products->get($row->product_id);

                if ($row->choice->isOpen()) {
                    $byProduct ??= $variants->sortBy([['sort_order', 'asc'], ['id', 'asc']])->groupBy('product_id');
                    $options = [];
                    $axisNames = null;

                    foreach ($product === null ? [] : $byProduct->get($row->product_id, []) as $variant) {
                        if (! $variant->is_active || $variant->trashed() || ($row->choice === BundleChoiceMode::List && ! in_array($variant->id, $row->choiceList ?? [], true))) {
                            continue;
                        }

                        $variant->setRelation('product', $product);
                        $axisNames ??= $axes[$variant->id] ?? null;
                        $options[] = new BundlePart($row->product_id, $variant->id, $row->qty, $position, $product, $variant, $labels[$variant->id] ?? null);
                    }

                    $parts[$bundleId][] = new BundlePart($row->product_id, null, $row->qty, $position, $product, null, null, $row->choice, $options, $axisNames);

                    continue;
                }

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
