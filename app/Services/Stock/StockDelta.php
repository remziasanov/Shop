<?php

declare(strict_types=1);

namespace App\Services\Stock;

/**
 * A unit and the signed difference a stocktake applies to its stock (IV-09). The unit is a variant, or a product without variants (`variantId` null).
 */
final readonly class StockDelta
{
    public function __construct(
        public int $productId,
        public ?int $variantId,
        public int $delta,
    ) {}
}
