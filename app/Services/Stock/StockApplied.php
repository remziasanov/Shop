<?php

declare(strict_types=1);

namespace App\Services\Stock;

/**
 * What a document operation really did to one line: `applied` is the signed change for a stocktake and the number of
 * pieces added or taken for a receipt or a return (0: the unit is not tracked, is deleted or is gone).
 */
final readonly class StockApplied
{
    public function __construct(
        public int $productId,
        public ?int $variantId,
        public int $applied,
        public ?int $stockBefore = null,
        public ?int $stockAfter = null,
        public int $reserved = 0,
    ) {}

    /** IV-09: more is held by reservations than is left. */
    public function reservedExceedsStock(): bool
    {
        return $this->stockAfter !== null && $this->stockAfter < $this->reserved;
    }
}
