<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Enums\AttributeType;
use App\Models\Category;
use App\Models\Product;
use App\Services\Access\AccessSet;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\StorefrontFilterSets;
use App\Services\Collections\Collections;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * The single-value filter pages of FL-14 «б» for the sitemap (20.6): per category, per list characteristic of its filter
 * set that is indexed by single value, per value that at least `seo_single_value_min_products` visible products of the
 * category and its subcategories carry. Counted for the given access (the sitemap is built for «Гость»). Nothing
 * before the migration from JSON has finished. One grouped query per characteristic for the whole catalog, added up
 * per category subtree in PHP; no window functions or CTEs.
 */
final class IndexableFilterPages
{
    /**
     * Per access set and characteristic: `values` (value id => slug, in display order) and `counts` (category id =>
     * value id => visible products of that category alone).
     *
     * @var WeakMap<AccessSet, array<int, array{values: array<int, string>, counts: array<int, array<int, int>>}>>
     */
    private WeakMap $stats;

    public function __construct(
        private readonly StorefrontFilterSets $sets,
        private readonly CategoryTree $tree,
        private readonly CatalogSettings $settings,
        private readonly Collections $collections,
    ) {
        $this->stats = new WeakMap;
    }

    /**
     * Paths (with the query string) of the indexable filter pages of the category.
     *
     * @return list<string>
     */
    public function pathsFor(Category $category, AccessSet $access): array
    {
        $indexable = [];

        foreach ($this->sets->for($category->id)->rows as $row) {
            $attribute = $row->attribute;

            if ($attribute !== null && $attribute->type === AttributeType::List && $attribute->index_single_value) {
                $indexable[] = $attribute;
            }
        }

        if ($indexable === []) {
            return [];
        }

        $min = max(1, $this->settings->seo_single_value_min_products);
        $categoryIds = $this->tree->descendantIds($category->id);
        $base = route('catalog.category', $category->slug, false);
        $paths = [];
        /** @var list<array{int, int}> $pairs */
        $pairs = [];

        foreach ($indexable as $attribute) {
            $stats = $this->statsFor($attribute->id, $access);
            $totals = [];

            // A product has exactly one category and one row per value, so the counts of the subtree simply add up.
            foreach ($categoryIds as $id) {
                foreach ($stats['counts'][$id] ?? [] as $valueId => $count) {
                    $totals[$valueId] = ($totals[$valueId] ?? 0) + $count;
                }
            }

            foreach ($stats['values'] as $valueId => $slug) {
                if (($totals[$valueId] ?? 0) >= $min) {
                    $pairs[] = [$attribute->id, $valueId];
                    $paths[$attribute->id.':'.$valueId] = $base.'?'.http_build_query(['a' => [$attribute->slug => [$slug]]]);
                }
            }
        }

        // CL-20 (б): a collection that replaces a filter page takes its place in the sitemap.
        return array_values(array_diff_key($paths, $this->collections->filterPageCollections($category->id, $pairs)));
    }

    /**
     * One grouped query per characteristic for the whole catalog (instead of one per category and characteristic, which
     * on a freshly loaded table with stale InnoDB statistics ran a bad join order 400+ times, D-214): visible products
     * per category and value, read once and added up per category subtree in PHP.
     *
     * @return array{values: array<int, string>, counts: array<int, array<int, int>>}
     */
    private function statsFor(int $attributeId, AccessSet $access): array
    {
        $cached = $this->stats[$access] ?? [];

        if (isset($cached[$attributeId])) {
            return $cached[$attributeId];
        }

        $query = Product::query()->active();
        $access->applyToProducts($query);

        $rows = $query
            ->join('product_attribute_values as pav', 'pav.product_id', '=', 'products.id')
            ->where('pav.attribute_id', $attributeId)
            ->whereNotNull('pav.attribute_value_id')
            ->groupBy('products.category_id', 'pav.attribute_value_id')
            ->toBase()
            ->select(['products.category_id', 'pav.attribute_value_id', DB::raw('count(*) as product_count')])
            ->cursor();

        $counts = [];

        // Streamed: only the aggregated counts stay in memory, not a row object per category and value.
        foreach ($rows as $row) {
            $counts[(int) $row->category_id][(int) $row->attribute_value_id] = (int) $row->product_count;
        }

        $values = [];

        foreach (DB::table('attribute_values')->where('attribute_id', $attributeId)->orderBy('sort_order')->orderBy('id')->get(['id', 'slug']) as $value) {
            $values[(int) $value->id] = (string) $value->slug;
        }

        $cached[$attributeId] = ['values' => $values, 'counts' => $counts];
        $this->stats[$access] = $cached;

        return $cached[$attributeId];
    }
}
