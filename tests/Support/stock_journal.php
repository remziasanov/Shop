<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Collection;

/**
 * @return Collection<int, StockMovement>
 */
function movements(?Product $product = null, ?ProductVariant $variant = null): Collection
{
    return StockMovement::query()
        ->when($product !== null, fn ($query) => $query->where('product_id', $product->id))
        ->when($variant !== null, fn ($query) => $query->where('variant_id', $variant->id))
        ->orderBy('id')->get();
}

/**
 * SJ-08: every row of a unit starts where the previous one ended.
 */
function assertJournalContinuous(Product $product, ?ProductVariant $variant = null): void
{
    $rows = movements($product, $variant)->where('is_variant_row', $variant !== null)->values();

    foreach ($rows->skip(1)->values() as $i => $row) {
        expect([$row->stock_before, $row->reserved_before])->toBe([$rows[$i]->stock_after, $rows[$i]->reserved_after], 'row '.$row->id);
    }

    $unit = ($variant ?? $product)->fresh();

    if ($rows->isNotEmpty()) {
        expect([$rows->last()->stock_after, $rows->last()->reserved_after])->toBe([$unit->stock_qty, $unit->reserved_qty]);
    }
}
