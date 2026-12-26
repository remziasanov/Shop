<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceMode;
use App\Models\Product;
use App\Models\ProductVariant;
use LogicException;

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
        /** BN-57: set for a choosable row, which is not a unit of stock until it is resolved. */
        public BundleChoiceMode $choice = BundleChoiceMode::None,
        /** @var list<BundlePart> the allowed active variants of a choosable row, each a resolved part */
        public array $options = [],
        /** «Цвет, Размер»: the axes of the variant, for the caption of the choice. */
        public ?string $axes = null,
    ) {}

    /** BN-57: the buyer still has to pick the variant. */
    public function isOpen(): bool
    {
        return $this->choice->isOpen();
    }

    /**
     * NF-161: a choosable row never reaches a price, a demand, the stock or a snapshot.
     *
     * @throws LogicException
     */
    public function assertResolved(): void
    {
        if ($this->isOpen()) {
            throw new LogicException('A choosable bundle row must be resolved to a variant first (product '.$this->productId.').');
        }
    }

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
        $this->assertResolved();

        return $this->variantId !== null ? $this->variant : $this->product;
    }

    /**
     * «p:5» / «v:7»: the key of the unit of stock.
     */
    public function unitKey(): string
    {
        $this->assertResolved();

        return $this->variantId !== null ? 'v:'.$this->variantId : 'p:'.$this->productId;
    }
}
