<?php

declare(strict_types=1);

namespace App\Services\Stock;

/**
 * BN-35: one line of stock accounting of a request: an ordinary position or one component of a bundle snapshot. The
 * operations of {@see StockService} work on these and know nothing about bundles.
 */
interface StockRow
{
    public function stockRowProductId(): ?int;

    public function stockRowVariantId(): ?int;

    public function stockRowVariantLabel(): ?string;

    public function stockRowQty(): int;

    /**
     * The part of the quantity really deducted / held.
     */
    public function stockRowApplied(): int;

    /**
     * Records the applied quantity; the component rows of a snapshot are saved by the service in one go.
     */
    public function markStockApplied(int $qty): void;
}
