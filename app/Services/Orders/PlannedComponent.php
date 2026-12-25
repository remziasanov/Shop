<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\OrderItemComponent;

/**
 * One component of a bundle line of the order editor (BN-40, BN-41). `row` is the stored snapshot row, null for a
 * line that is being added; then the other figures come from the current catalog. Money is kopecks.
 */
final class PlannedComponent
{
    public function __construct(
        public readonly ?OrderItemComponent $row,
        public readonly ?int $productId,
        public readonly ?int $variantId,
        public readonly int $unitQty,
        public readonly string $name,
        public readonly ?string $variantLabel,
        public readonly string $sku,
        public readonly string $unit,
        /** Purchase price of a piece as stored in the snapshot (decimal string). */
        public readonly ?string $cost,
        /** The price of one piece for the group of the order, null when the unit is gone from the database. */
        public readonly ?int $price,
        /** The unit left the catalog or became a card with variants: the line cannot grow. */
        public readonly bool $gone,
        public readonly int $position,
    ) {}

    public function displayName(): string
    {
        return $this->variantLabel !== null && $this->variantLabel !== '' ? $this->name.' ('.$this->variantLabel.')' : $this->name;
    }
}
