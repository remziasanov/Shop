<?php

declare(strict_types=1);

namespace App\Services\Variants;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\ItemMeasures;
use Illuminate\Support\Str;

/**
 * Snapshot of a sold unit for `order_items` (VR-12): the product or one of its variants with its article, barcode and
 * label «Цвет: красный, Размер: M» and the purchase price (RP-05: of the variant, else of the card; always taken, also
 * while reports are off). Sale prices and quantity are added by the caller.
 */
final class OrderItemSnapshot
{
    public function __construct(
        private readonly VariantLabel $labels,
        private readonly ItemMeasures $measures,
        private readonly DeliveryFeatures $delivery,
    ) {}

    /**
     * @return array{product_id: int, variant_id: int|null, sku: string, variant_label: string|null, barcode: string|null, name: string, unit: string, cost_price: string|null}
     */
    public function for(Product $product, ?ProductVariant $variant = null): array
    {
        return [
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'sku' => $variant !== null ? $variant->sku : $product->sku,
            'variant_label' => $variant !== null ? ($this->labels->for($variant) ?: null) : null,
            'barcode' => $variant?->barcode,
            'name' => Str::limit($product->name, 500, ''),
            'unit' => $product->unit,
            'cost_price' => $variant->cost_price ?? $product->cost_price,
        ];
    }

    /**
     * WD-05: the weight and size of a unit at this moment, empty while weight and dimensions are off. The columns are not
     * mass assignable: write them with `forceFill()`.
     *
     * @return array{}|array{weight_g: int, length_mm: int, width_mm: int, height_mm: int}
     */
    public function measures(Product $product, ?ProductVariant $variant = null): array
    {
        if (! $this->delivery->dimensions()) {
            return [];
        }

        $measure = $this->measures->for($product, $variant);

        return ['weight_g' => $measure->weightG, 'length_mm' => $measure->lengthMm, 'width_mm' => $measure->widthMm, 'height_mm' => $measure->heightMm];
    }
}
