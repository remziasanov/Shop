<?php

declare(strict_types=1);

namespace App\Services\Variants;

use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The human label of a variant: «Цвет: красный, Размер: M», in the axis order of its card (VR-12).
 */
final class VariantLabel
{
    public function for(ProductVariant $variant): string
    {
        return $this->forMany([$variant])[$variant->id] ?? '';
    }

    /**
     * Labels of several variants with two queries.
     *
     * @param  iterable<ProductVariant>  $variants
     * @return array<int, string> by variant id
     */
    public function forMany(iterable $variants): array
    {
        $variants = collect($variants);

        if ($variants->isEmpty()) {
            return [];
        }

        $rows = DB::table('product_variant_values as pvv')
            ->join('option_types as ot', 'ot.id', '=', 'pvv.option_type_id')
            ->join('option_values as ov', 'ov.id', '=', 'pvv.option_value_id')
            ->whereIn('pvv.variant_id', $variants->pluck('id')->all())
            ->get(['pvv.variant_id', 'pvv.option_type_id', 'ot.name as type_name', 'ov.value as value_text']);

        $axes = DB::table('product_options')
            ->whereIn('product_id', $variants->pluck('product_id')->unique()->all())
            ->get(['product_id', 'option_type_id', 'sort_order']);

        $order = [];

        foreach ($axes as $axis) {
            $order[(int) $axis->product_id][(int) $axis->option_type_id] = (int) $axis->sort_order;
        }

        $labels = [];
        // Grouped once: a search of all rows for every variant is quadratic on a batch of the sales report.
        $byVariant = $rows->groupBy('variant_id');

        foreach ($variants as $variant) {
            /** @var Collection<int, object> $own */
            $own = $byVariant->get($variant->id, collect())->sortBy(
                fn (object $row): array => [$order[$variant->product_id][(int) $row->option_type_id] ?? PHP_INT_MAX, (int) $row->option_type_id],
            );

            $labels[$variant->id] = $own
                ->map(fn (object $row): string => __('variants.label.pair', ['option' => $row->type_name, 'value' => $row->value_text]))
                ->implode(__('variants.label.separator'));
        }

        return $labels;
    }

    /**
     * {@see forMany()} with one query instead of two, for a page with a query budget (QO-02).
     *
     * @param  iterable<ProductVariant>  $variants
     * @return array<int, string> by variant id
     */
    public function forManyJoined(iterable $variants): array
    {
        $ids = collect($variants)->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        $rows = DB::table('product_variant_values as pvv')
            ->join('option_types as ot', 'ot.id', '=', 'pvv.option_type_id')
            ->join('option_values as ov', 'ov.id', '=', 'pvv.option_value_id')
            ->join('product_variants as pv', 'pv.id', '=', 'pvv.variant_id')
            ->leftJoin('product_options as po', function ($join): void {
                $join->on('po.product_id', '=', 'pv.product_id')->on('po.option_type_id', '=', 'pvv.option_type_id');
            })
            ->whereIn('pvv.variant_id', $ids)
            ->get(['pvv.variant_id', 'pvv.option_type_id', 'ot.name as type_name', 'ov.value as value_text', 'po.sort_order']);

        return $rows->groupBy('variant_id')->map(
            fn (Collection $own): string => $own
                ->sortBy(fn (object $row): array => [$row->sort_order === null ? PHP_INT_MAX : (int) $row->sort_order, (int) $row->option_type_id])
                ->map(fn (object $row): string => __('variants.label.pair', ['option' => $row->type_name, 'value' => $row->value_text]))
                ->implode(__('variants.label.separator')),
        )->all();
    }
}
