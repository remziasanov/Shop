<?php

declare(strict_types=1);

namespace App\Services\Stock;

/**
 * A unit and a number of pieces to add to or take from its stock. The unit is a variant, or a product without variants (`variantId` null).
 */
final readonly class StockQuantity
{
    public function __construct(
        public int $productId,
        public ?int $variantId,
        public int $qty,
    ) {}
}
