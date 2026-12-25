<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Models\Product;
use App\Models\ProductVariant;

/**
 * One component of a bundle with the models it is made of. `product` / `variant` are null when the row is gone; a
 * variant carries its card as the `product` relation.
 */
final readonly class BundlePart
{
    public function __construct(
        public int $productId,
        public ?int $variantId,
        public int $qty,
        public int $position,
        public ?Product $product,
        public ?ProductVariant $variant,
        /** «Цвет: красный, Размер: M» of a variant component (only where it is shown). */
        public ?string $label = null,
    ) {}

    /**
     * «Name (label)» of the component.
     */
    public function name(): string
    {
        $name = $this->product->name ?? '';

        return $this->label === null || $this->label === '' ? $name : $name.' ('.$this->label.')';
    }

    /**
     * The unit of stock and price: the variant, else the product; null when gone.
     */
    public function unit(): Product|ProductVariant|null
    {
        return $this->variantId !== null ? $this->variant : $this->product;
    }

    /**
     * «p:5» / «v:7»: the key of the unit of stock.
     */
    public function unitKey(): string
    {
        return $this->variantId !== null ? 'v:'.$this->variantId : 'p:'.$this->productId;
    }
}
